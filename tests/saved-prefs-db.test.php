<?php
/**
 * What the Preferences dialog lists, and the delete behind each button,
 * against a real database (#3975).
 *
 * THE RULE. The list holds the rows of the signed-in user only, each with a
 * name. "keys" holds every row, also one that no group shows, so that the
 * deletes of "Reset all preferences" leave no row of this user and touch no
 * row of another. A key with a space, a percent sign or a slash is stored and
 * deleted under its real name through the real router. A table that does not
 * read is an error, never "nothing is saved".
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP, once the class exists.
 *
 * Usage: php tests/saved-prefs-db.test.php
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
use FOG\Base\FOGBase;
use FOG\Items\User;
use FOG\Managers\UserPrefManager;
use FOG\Pages\DashboardPage;
use FOG\Router\Route;

if (!is_file(dirname(__DIR__) . '/packages/web/src/Util/SavedPrefs.php')) {
    echo "FAIL src/Util/SavedPrefs.php does not exist\n";
    exit(1);
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    require_once __DIR__ . '/lib/api-write-safety-db.php';
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP saved preferences checks: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';
$pdo = efdBoot('savedprefs');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
ini_set('error_log', FOG_LOG_DIR . '/saved-prefs.log');
$pdo->exec("SET sql_mode = ''");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'second', 'x')");

/**
 * The page, with its answer captured in place of the exit.
 */
class SavedPrefsPage extends DashboardPage
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

$as = static function (int $id) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['host.view']]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$store = static function (int $user, array $prefs) use ($t) {
    foreach ($prefs as $key => $value) {
        $t->check("$key is stored", (new UserPrefManager())->store($user, $key, $value));
    }
};
$keysOf = static function (int $user): array {
    return array_map('strval', array_keys((new UserPrefManager())->fetchAll($user)));
};
$ask = static function (): array {
    try {
        (new SavedPrefsPage())->savedprefs();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
/**
 * The groups as "title/button: name (note) [number of keys]" lines.
 */
$lines = static function (array $body): array {
    $out = [];
    foreach ($body['groups'] ?? [] as $group) {
        foreach ($group['rows'] as $row) {
            $out[] = $group['title'] . '/' . $group['button'] . ': ' . $row['name']
                . ('' === $row['note'] ? '' : ' (' . $row['note'] . ')') . ' [' . count($row['keys']) . ']';
        }
    }
    return $out;
};
$same = static function (string $label, array $want, array $got) use ($t) {
    $t->check($label . "\n  want " . json_encode($want) . "\n  got  " . json_encode($got), $want === $got);
};

// ------------------------------------------------------------ nothing saved
$as(1);
list($status, $body) = $ask();
$t->check('nothing saved: 200', 200 === $status);
$same('nothing saved: the empty list', ['keys' => [], 'groups' => [], 'empty' => true], $body);

// ---------------------------------------------------------------- the names
$hide = static function (?int $until): string {
    return (string)json_encode(['stamp' => 's', 'until' => $until]);
};
$until = time() + 604800;
$store(1, ['notice.stored-key' => $hide(time() - 5)]);
list(, $body) = $ask();
$same('an expired notice alone: nothing shows, and its key is known', [
    'keys' => ['notice.stored-key'], 'groups' => [], 'empty' => true
], $body);
$store(1, ['display.theme' => 'dark']);
list(, $body) = $ask();
$t->check('a theme alone is no row, but it is something saved', [] === $body['groups'] && false === $body['empty']);

FogTestHarness::getStatic('FOGBase', 'HookManager')->register('NOTICES_DATA', static function ($arguments) {
    $arguments['notices']['demo'] = [[
        'key' => 'raised', 'stamp' => '1', 'level' => 'warning', 'title' => 'A demo notice', 'text' => 'x'
    ]];
});
$saved = [
    'notice.plugin-update' => $hide(null),
    'notice.login-retention' => $hide($until),
    'notice.https-certificate' => $hide(null),
    'notice.plugin.demo.raised' => $hide(null),
    'notice.plugin.demo.gone' => $hide(null),
    'notice.broken' => 'no json',
    'dt.host..dataTable' => '{}',
    'dt.host.list.dataTable' => '{}',
    'dt.host.list.dataTable.searchrow' => '1',
    'dt.host.list.dataTable.group' => 'imagename',
    'dt.host.edit.host-snapins' => '{}',
    'dt.image.list.dataTable.searchrow' => '1',
    'dt.noplugin.list.dataTable' => '{}',
    'dt.gone..dataTable.searchrow' => '1',
    'dt.odd' => '{}',
    'dt.gone.list.lonely.group' => 'name',
    'logviewer.linesToShow' => '50',
    'logviewer.reverseOrder' => '0',
    'display.language' => 'fr',
    'display.timezone' => 'UTC',
    'display.timeformat' => 'iso',
    'other.key' => '1',
    '12345' => '1'
];
$odd = ['a key with spaces' => '1', '100% <b>bold</b>/x' => '1', 'a%20b' => '1', 'x+y?z#w' => '1', 'é/ü' => '1'];
$store(1, $saved + $odd);
$store(2, ['dt.host.list.dataTable' => '{"mine":2}', 'display.theme' => 'light', 'other.key' => '2']);
list($status, $body) = $ask();
$date = FOGBase::formatTime('@' . $until, FOGBase::displayFormat('datetime-short'));
$want = [
    'Hidden notices/Show again: HTTPS certificate (permanently) [1]',
    "Hidden notices/Show again: Host login records are kept forever (until $date) [1]",
    'Hidden notices/Show again: Plugins need a database update (permanently) [1]',
    'Hidden notices/Show again: A demo notice (permanently) [1]',
    'Hidden notices/Show again: notice.plugin.demo.gone (permanently) [1]',
    'Table layouts/Reset: dt.noplugin.list.dataTable [1]',
    'Table layouts/Reset: dt.gone..dataTable.searchrow [1]',
    'Table layouts/Reset: Hosts [4]',
    'Table layouts/Reset: dt.gone.list.lonely.group [1]',
    'Table layouts/Reset: Hosts (edit / host-snapins) [1]',
    'Table layouts/Reset: Images [1]',
    'Log viewer/Reset: Lines and order [2]',
    'Other/Reset: 100% <b>bold</b>/x [1]',
    'Other/Reset: 12345 [1]',
    'Other/Reset: a key with spaces [1]',
    'Other/Reset: a%20b [1]',
    'Other/Reset: dt.odd [1]',
    'Other/Reset: notice.broken [1]',
    'Other/Reset: other.key [1]',
    'Other/Reset: x+y?z#w [1]',
    'Other/Reset: é/ü [1]'
];
$got = $lines($body);
sort($want);
sort($got);
$same('each row has its name, its button and its keys', $want, $got);
$same(
    'the groups are in order',
    ['notices', 'tables', 'log', 'other'],
    array_column($body['groups'], 'id')
);
foreach ($body['groups'] as $group) {
    $ids = array_column($group['rows'], 'id');
    $t->check("each row of {$group['id']} has its own id", count($group['rows']) === count(array_unique($ids)));
}
$keys = $body['keys'];
$t->check('"keys" holds every row, as text', $keysOf(1) === $keys && in_array('12345', $keys, true));
$t->check('and the keys of the expired notice and the settings', !array_diff(
    ['notice.stored-key', 'display.theme', 'display.language', 'display.timezone', 'display.timeformat'],
    $keys
));

// ---------------------------------------------- who asks: never the request
$_GET['userID'] = $_POST['userID'] = $_GET['id'] = '1';
$GLOBALS['id'] = 1;
$as(2);
list(, $body) = $ask();
$same('another user gets their own rows', ['Table layouts/Reset: Hosts [1]', 'Other/Reset: other.key [1]'], $lines($body));

// An impersonation: user 1 acts as user 2, and the preferences are user 2's.
session_id('savedprefs' . getmypid());
$_SESSION = [Identity::SESSION_REAL => 1, Identity::SESSION_MASK => 2, Identity::SESSION_SPAN => 'span'];
$t->check('the test is an impersonation', Identity::isImpersonating());
list(, $body) = $ask();
$t->check('an impersonation lists the impersonated user', $keysOf(2) === $body['keys']);
FogTestHarness::setStatic('FOGBase', 'reqmethod', 'DELETE');
Route::userpref('other.key');
$t->check('and resets that user', !in_array('other.key', $keysOf(2), true));
$t->check('not the administrator', in_array('other.key', $keysOf(1), true));
$_SESSION = [];

// ------------------------------------------------------- the list fails
$as(1);
$pdo->exec('RENAME TABLE `userPrefs` TO `prefsGone`');
list($status, $body) = $ask();
$pdo->exec('RENAME TABLE `prefsGone` TO `userPrefs`');
$t->check('a table that does not read is an error, got ' . $status, 500 === $status);
$t->check('that says so, with no SQL', 'The saved preferences cannot be read.' === ($body['error'] ?? null));
$t->check('and lists nothing', !isset($body['keys']));

// ------------------------------------------- the deletes, through the router
if ('' === problemCgiBinary()) {
    $t->check('php-cgi is installed', false);
    $t->finish();
}
$token = hash('sha256', 'usertoken');
$pdo->exec("UPDATE `users` SET `uAllowAPI` = '1', `uAPIToken` = 'sha256:$token' WHERE `uId` = 1");
foreach (['FOG_API_ENABLED' => '1', 'FOG_API_TOKEN' => 'sha256:' . hash('sha256', 'servertoken'), 'FOG_WEB_ROOT' => '/fog/'] as $name => $value) {
    $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$name, $value]);
}
$request = static function (string $method, string $key, string $data = '') use ($database): array {
    // As fogPrefUrl() sends it.
    $path = str_replace('%2F', '/', rawurlencode($key));
    return wsafeRequest(__FILE__, $database, $method, '/fog/system/userpref/' . $path, $data);
};
$pdo->exec('DELETE FROM `userPrefs` WHERE `upUserID` = 1');
foreach (array_keys($odd) as $key) {
    $answer = $request('POST', $key, (string)json_encode(['value' => 'v']));
    $t->check("POST $key: 200, got {$answer['status']} {$answer['body']} {$answer['log']}", 200 === $answer['status']);
    $same("POST $key stores the real key", [$key], $keysOf(1));
    $answer = $request('GET', $key);
    $t->check("GET $key reads it", 'v' === (json_decode($answer['body'], true)['value'] ?? null));
    $answer = $request('DELETE', $key);
    $t->check("DELETE $key: 200, got {$answer['status']}", 200 === $answer['status']);
    $same("DELETE $key deletes the row", [], $keysOf(1));
}
foreach (['GET', 'POST', 'DELETE'] as $method) {
    $answer = $request($method, "\xFFx", '{"value":"v"}');
    $t->check("$method of a key that is not UTF-8: 400, got {$answer['status']}", 400 === $answer['status']);
}
$answer = $request('DELETE', 'other.key');
$t->check('a row that another tab deleted counts as done, got ' . $answer['status'], 200 === $answer['status']);

// Reset all preferences: one delete for each key of the list.
$store(1, ['display.theme' => 'dark', 'dt.host.list.dataTable' => '{}', 'a b/c%' => '1', 'notice.stored-key' => $hide(5)]);
list(, $body) = $ask();
$others = $pdo->query('SELECT * FROM `userPrefs` WHERE `upUserID` <> 1 ORDER BY `upID`')->fetchAll(\PDO::FETCH_ASSOC);
foreach ($body['keys'] as $key) {
    $request('DELETE', $key);
}
$same('after a reset of all, the user has no row', [], $keysOf(1));
$t->check('and the rows of another user are the same', count($others) > 0
    && $others === $pdo->query('SELECT * FROM `userPrefs` WHERE `upUserID` <> 1 ORDER BY `upID`')->fetchAll(\PDO::FETCH_ASSOC));

$t->finish();
