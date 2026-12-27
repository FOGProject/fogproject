<?php
/**
 * The four checks behind the notices, against a real database (#3974).
 *
 * THE RULE. A check answers "the problem is there", "nothing is wrong" or "I
 * cannot tell". A problem shows. "Nothing is wrong", from a check that ran
 * now, deletes the hide choice of the user, so a problem that comes back shows
 * again. "I cannot tell" (a table that does not read), an answer from the
 * session, a missing permission and an impersonation delete nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP, once the class exists.
 *
 * Usage: php tests/notices-db.test.php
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

use FOG\Auth\Identity;
use FOG\Items\User;
use FOG\Managers\UserPrefManager;
use FOG\Util\Notices;
use FOG\Util\StoredSecret;

if (!is_file(dirname(__DIR__) . '/packages/web/src/Util/Notices.php')) {
    echo "FAIL src/Util/Notices.php does not exist\n";
    exit(1);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP notices checks: FOG_TEST_DSN not set\n";
    exit(0);
}

// Before boot, so init.php's own default does not take the name. No key is in
// it, so a canary means "the key is missing".
$pki = (string)tempnam(sys_get_temp_dir(), 'fog-notices-');
unlink($pki);
define('FOG_PKI_DIR', $pki);

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('notices');
$t = new FogChecks();
// The tables that go away below write their faults here.
ini_set('error_log', FOG_LOG_DIR . '/notices.log');
$t->check('FOG\Util\Notices exists', class_exists(Notices::class));
if (!class_exists(Notices::class)) {
    $t->finish();
}

/**
 * The manager of the plugin "demo", with two database steps.
 */
class demoManager
{
    /**
     * @return array
     */
    public function schema()
    {
        return ['one', 'two'];
    }
}

$pdo->exec("SET sql_mode = ''");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'second', 'x'), (3, 'viewer', 'x')");

$as = static function (int $id) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['*'], 3 => ['host.view']]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
/**
 * What a new request has not read yet.
 */
$forget = static function () {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic(StoredSecret::class, 'usable', false);
};
$setting = static function (string $key, string $value) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)'
        . ' ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
    )->execute([$key, $value]);
};
$session = [];
$certificate = static function (?int $validTo) use (&$session) {
    @unlink(FOG_CACHE_DIR . '/cert-expiry.cache.json');
    $session['cert_expiry'] = ['ts' => time(), 'validTo' => $validTo];
};
$load = static function (bool $fresh = false, int $later = 0) use (&$session, $forget): array {
    $forget();
    return array_column(Notices::visible($fresh, time() + $later, $session), null, 'key');
};
$manager = new UserPrefManager();
$hide = static function (int $user, array $notice, ?int $until = null) use ($manager): bool {
    return $manager->store(
        $user,
        'notice.' . $notice['key'],
        (string)json_encode(['stamp' => $notice['stamp'], 'until' => $until])
    );
};
$has = static function (int $user, string $key) use ($manager): bool {
    return '' !== $manager->fetch($user, 'notice.' . $key);
};

// --------------------------------------------------------- nothing is wrong
$as(1);
$certificate(time() + 300 * 86400);
$t->check('a server with no problem shows nothing', [] === $load(true));

// ------------------------------------------------------- the four problems
$pdo->exec(
    'INSERT INTO `plugins` (`pID`, `pName`, `pInstalled`, `pState`, `pVersion`, `pSchema`) '
    . "VALUES (1, 'demo', '1', '1', '1.0', 1)"
);
$pdo->exec("INSERT INTO `userTracking` (`utHostID`, `utUserName`) VALUES (1, 'someone')");
$setting('FOG_USERTRACKING_RETENTION_DAYS', '0');
$setting(StoredSecret::CANARY_SETTING, 'fogsec1:' . str_repeat('a', 32) . '|' . str_repeat('b', 32));
$end = time() + 20 * 86400 - 60;
$certificate($end);
$t->check('inside five minutes the first answer stays', [] === $load());
$all = ['stored-key', 'plugin-update', 'login-retention', 'https-certificate'];
$seen = $load(true);
$t->check('a fresh load shows each problem, got ' . implode(',', array_keys($seen)), $all === array_keys($seen));
$t->check('one plugin waits', 0 === strpos($seen['plugin-update']['title'] ?? '', '1 plugin '));
$t->check('the certificate has 20 days', false !== strpos($seen['https-certificate']['title'] ?? '', '20 days'));
$t->check('six minutes later a normal load checks again', $all === array_keys($load(false, 360)));

Notices::forgetCertificate($session);
$t->check(
    'a new certificate drops each kept end time, and no other answer',
    !isset($session['cert_expiry'])
    && !isset($session[Notices::SESSION_KEY][1]['https-certificate'])
    && isset($session[Notices::SESSION_KEY][1]['stored-key'])
    && !is_file(FOG_CACHE_DIR . '/cert-expiry.cache.json')
);
$certificate($end);

$as(3);
$t->check('a user without the permissions gets two', ['stored-key', 'https-certificate'] === array_keys($load()));

// ------------------------------------------------------------------ hiding
$as(1);
foreach ($seen as $notice) {
    $t->check('the choice for ' . $notice['key'] . ' is stored', $hide(1, $notice));
}
$t->check('a permanent choice hides on the next load', [] === $load(true));
$t->check('and keeps the choice', $has(1, 'stored-key') && $has(1, 'plugin-update'));
$as(2);
$t->check('another user still sees each notice', $all === array_keys($load()));
$as(1);
$hide(1, $seen['stored-key'], time() + 604800);
$t->check('a choice for a week hides now', !isset($load()['stored-key']));
$t->check('and not after the week', isset($load(false, 604801)['stored-key']));
// Two tabs: the last choice wins, with no error.
$t->check('a second choice is no error', $hide(1, $seen['stored-key']) && $hide(1, $seen['stored-key'], 5));
$t->check('and the last one counts', isset($load(true)['stored-key']));
$t->check('and there is one row', 1 === (int)$pdo->query(
    "SELECT COUNT(*) FROM `userPrefs` WHERE `upUserID` = 1 AND `upKey` = 'notice.stored-key'"
)->fetchColumn());
$hide(1, $seen['stored-key']);

// ------------------------------------------------------- the stamp changes
$pdo->exec("UPDATE `plugins` SET `pVersion` = '1.1'");
$t->check('a new plugin version shows the hidden notice again', ['plugin-update'] === array_keys($load(true)));
$pdo->exec("UPDATE `plugins` SET `pVersion` = '1.0'");
$certificate(time() - 60);
$t->check('a certificate that has expired shows again', ['https-certificate'] === array_keys($load(true)));
$certificate($end + 86400);
$t->check('and so does another end date', ['https-certificate'] === array_keys($load(true)));

// ------------------------------------------------------- it cannot tell
$pdo->exec('RENAME TABLE `userTracking` TO `utGone`, `plugins` TO `pGone`');
$certificate(null);
$t->check('tables that do not read show no notice, and the request goes on', [] === $load(true));
$pdo->exec('RENAME TABLE `utGone` TO `userTracking`, `pGone` TO `plugins`, `globalSettings` TO `gGone`');
$t->check('nor do settings that do not read', [] === $load(true));
$pdo->exec('RENAME TABLE `gGone` TO `globalSettings`');
foreach ($all as $key) {
    $t->check("a check that cannot tell keeps the choice for $key", $has(1, $key));
}
$certificate($end);

// ------------------------------------------- solved, and who deletes the choice
$hide(2, $seen['login-retention']);
$hide(3, $seen['login-retention']);
$load(true);
$setting('FOG_USERTRACKING_RETENTION_DAYS', '365');
$as(3);
$load(true);
$t->check('a missing permission deletes nothing', $has(3, 'login-retention'));

// An impersonation: user 1 acts as user 2.
$as(2);
session_id('notices' . getmypid());
$_SESSION = [Identity::SESSION_REAL => 1, Identity::SESSION_MASK => 2, Identity::SESSION_SPAN => 'span'];
$t->check('the test is an impersonation', Identity::isImpersonating());
$load(true);
$t->check('a read during an impersonation deletes nothing', $has(2, 'login-retention'));
$_SESSION = [];

$as(1);
$load(true);
$t->check('a check that ran now deletes the choice', !$has(1, 'login-retention'));
$t->check('of this user and this notice only', $has(2, 'login-retention') && $has(1, 'stored-key'));
// The session of user 1 now holds "nothing is wrong".
$hide(1, $seen['login-retention']);
$load();
$t->check('an answer from the session deletes nothing', $has(1, 'login-retention'));
$load(true);
$setting('FOG_USERTRACKING_RETENTION_DAYS', '0');
$t->check('so the problem that came back shows again', ['login-retention'] === array_keys($load(true)));

$t->finish();
