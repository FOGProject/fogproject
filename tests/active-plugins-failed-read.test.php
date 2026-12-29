<?php
/**
 * FOGBase::getActivePlugins() tells a failed read from "no plugins" (#3909).
 *
 * getSetting() answers null for a setting with no row and for a read that
 * failed, and Route::getIds() answers an empty list for both. So a database
 * fault gave no plugins, and the limits that a plugin adds did not apply to
 * that request.
 *
 * The real PDODB runs on in-memory SQLite. SQLite has its own error numbers,
 * so the cases set the code that MySQL gives. The entry points run on a real
 * server in tests/plugin-read-fault-entry-points-db.test.php.
 *
 * Requires no database server.
 *
 * Usage: php tests/active-plugins-failed-read.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Db\PDODB;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/service-log-fixture.php';

FogTestHarness::boot('active-plugins-failed-read');

/**
 * PDODB, with reads that fail on request.
 */
class FailingPluginsDb extends PDODB
{
    /**
     * A statement that holds this text fails, '' for none.
     *
     * @var string
     */
    public $match = '';
    /**
     * The MySQL error code of a read that fails.
     *
     * @var int
     */
    public $code = 0;
    /**
     * How many of the next matching reads fail.
     *
     * @var int
     */
    public $times = PHP_INT_MAX;
    /**
     * Whether the read fails in execute(). It fails in prepare() otherwise.
     *
     * @var bool
     */
    public $inExecute = false;
    /**
     * The statements that ran.
     *
     * @var string[]
     */
    public $ran = [];
    /**
     * Runs the statement, changed to one that fails when it is to fail.
     *
     * @param string $sql       the statement
     * @param array  $data      the values for vsprintf()
     * @param array  $paramvals the bound values
     *
     * @return PDODB
     */
    public function query($sql, $data = [], $paramvals = [])
    {
        $this->ran[] = (string)$sql;
        if ('' === $this->match
            || $this->times < 1
            || false === strpos($sql, $this->match)
        ) {
            return parent::query($sql, $data, $paramvals);
        }
        --$this->times;
        parent::query(
            $this->inExecute
                ? 'SELECT abs(-9223372036854775807 - 1)'
                : 'SELECT * FROM `no_such_table`'
        );
        $this->errorCode = $this->code;
        return $this;
    }
}

$t = new FogChecks();
if (!extension_loaded('pdo_sqlite')) {
    // Not a skip: this is the only test of these cases without a server.
    $t->check('pdo_sqlite is loaded', false);
    $t->finish();
}

$lite = new \PDO('sqlite::memory:');
$lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$lite->exec(
    'CREATE TABLE `globalSettings` '
    . '(`settingKey` TEXT PRIMARY KEY, `settingValue` TEXT)'
);
$columns = FOGCore::getClass('Plugin', '', true)['databaseFields'];
$lite->exec('CREATE TABLE `plugins` (`' . implode('` TEXT, `', $columns) . '` TEXT)');
$lite->exec(
    'INSERT INTO `plugins` (`' . $columns['id'] . '`, `' . $columns['name'] . '`, `'
    . $columns['installed'] . '`, `' . $columns['state'] . "`) VALUES "
    . "(1, 'Alpha', 1, 1), (2, 'beta', 0, 0)"
);
FogTestHarness::setStatic(PDODB::class, '_link', $lite);
FogTestHarness::setStatic(PDODB::class, '_dbName', 'main');
$db = new FailingPluginsDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

/**
 * Reads the plugins with nothing cached.
 *
 * @param string|null $enabled The setting's value, null for no row.
 * @param string      $match   A statement that holds this text fails.
 * @param int         $code    With this MySQL error code.
 *
 * @return array|null
 */
$ask = static function ($enabled, $match = '', $code = 0) use ($lite, $db) {
    $lite->exec('DELETE FROM `globalSettings`');
    if (null !== $enabled) {
        $lite->prepare('INSERT INTO `globalSettings` VALUES (?, ?)')
            ->execute(['FOG_PLUGINSYS_ENABLED', $enabled]);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    $db->match = $match;
    $db->code = $code;
    $db->times = PHP_INT_MAX;
    $plugins = FogTestHarness::callStatic('FOGBase', 'getActivePlugins');
    $db->match = '';
    return $plugins;
};

$t->check('a good read gives the installed plugins', ['alpha'] === $ask('1'));
$t->check('plugins switched off: none', [] === $ask('0'));
$t->check('an empty value: none', [] === $ask(''));
$t->check('a missing row: none', [] === $ask(null));
$t->check('a missing settings table: none', [] === $ask('1', 'FOG_PLUGINSYS_ENABLED', 1146));
$t->check('a missing plugins table: none', [] === $ask('1', '`plugins`', 1146));

foreach ([false => 'prepare()', true => 'execute()'] as $inExecute => $where) {
    $db->inExecute = (bool)$inExecute;
    $t->check(
        "the setting's read fails in $where: not known",
        null === $ask('1', 'FOG_PLUGINSYS_ENABLED', 1205)
    );
    $t->check(
        "the list's read fails in $where: not known",
        null === $ask('1', '`plugins`', 1205)
    );
}
$db->inExecute = false;

// The row is there, and the second question says so.
$lite->exec("UPDATE `globalSettings` SET `settingValue` = '1'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$db->match = 'FOG_PLUGINSYS_ENABLED';
$db->code = 1205;
$db->times = 1;
$t->check(
    'a read of the setting that fails once: not known',
    null === FogTestHarness::callStatic('FOGBase', 'getActivePlugins')
);
$db->match = '';

// setEnv() is the one caller.
$ask('1');
$db->match = '`plugins`';
$db->times = PHP_INT_MAX;
FOGCore::setEnv();
$t->check('setEnv() after a failed read: marked', true === FOGBase::$pluginsUnread);
$t->check('and the list is an array', [] === FOGBase::$pluginsinstalled);
$db->match = '';
FOGCore::setEnv();
$t->check('setEnv() after a good read: not marked', false === FOGBase::$pluginsUnread);
$t->check('and the list is there', ['alpha'] === FOGBase::$pluginsinstalled);

// What needs no web request to show: a login from iPXE or FOS, and the
// object limit of a user that a boot PIN or a content transfer names.
$fake = FogTestHarness::fakeDb();
FogTestHarness::setStatic('Authorization', '_permCache', [5 => ['host.view'], 6 => ['*']]);
$t->check('good read: a user without a site limit reaches a host', Authorization::objectInScope('host', 3, 5));
$t->check('and no object can be refused to that user', !Authorization::mayRefuseObject('host', 5));
FOGBase::$pluginsUnread = true;
$t->check('failed read: an object can be refused', Authorization::mayRefuseObject('host', 5));
$t->check('failed read: no user with limits reaches it', !Authorization::objectInScope('host', 3, 5));
$t->check('failed read: a full administrator does', Authorization::objectInScope('host', 3, 6));
FogTestHarness::setStatic('FOGBase', 'DB', $db);
// One password sign-in: whether it is refused, how often it reads the
// account, and how often it writes to the audit log.
$signIn = static function () use ($db): array {
    $before = count($db->ran);
    $refused = false === (new User())->passwordValidate('person', 'secret');
    $ran = array_slice($db->ran, $before);
    return [
        $refused,
        count(preg_grep('/FROM `users`/', $ran) ?: []),
        count(preg_grep('/INSERT INTO `auditLog`/', $ran) ?: []),
    ];
};
list($refused, $reads, $audits) = $signIn();
$t->check('failed read: a password sign-in is refused', $refused);
$t->check('before it reads the account', 0 === $reads);
$t->check('and the refusal goes to the audit log', 1 === $audits);
FOGBase::$pluginsUnread = false;
list(, $reads) = $signIn();
$t->check('good read: it reads the account', $reads > 0);

// A daemon loads the plugins once, at its start.
$dir = dirname(FOG_CACHE_DIR) . '/daemon';
mkdir($dir . '/commons', 0700, true);
file_put_contents(
    $dir . '/commons/base.inc.php',
    '<?php namespace FOG\Base; class FOGCore { public static $pluginsUnread = true;'
    . ' public static function getSetting($key) { return ""; } }'
    // The real boot autoloads these two; service_lib.php names its log and
    // writes to it with them.
    . ' require ' . var_export(dirname(__DIR__) . '/packages/web/src/Util/SyncPathRules.php', true) . ';'
    . ' require ' . var_export(dirname(__DIR__) . '/packages/web/src/Util/ServiceLog.php', true) . ';'
);
file_put_contents(
    $dir . '/daemon.php',
    '<?php define("WEBROOT", ' . var_export($dir, true) . '); define("DS", "/");'
    . ' define("FOG_LOG_DIR", ' . var_export($dir, true) . ');'
    . ' require ' . var_export(slfLibrary($dir), true) . ';'
    . ' echo "STARTED";'
);
$out = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/daemon.php') . ' 2>&1', $out, $status);
$t->check('failed read: a daemon ends, for its supervisor to start it again', 1 === $status);
$t->check('and does not go on without the plugins', false === strpos(implode('', $out), 'STARTED'));
$t->check(
    'and its log says why',
    false !== strpos((string)@file_get_contents($dir . '/servicemaster.log'), 'list of plugins')
);

$t->finish();
