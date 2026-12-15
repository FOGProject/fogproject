<?php
/**
 * A setting saved through Setting::save() flushes the settings cache (#2684).
 *
 * The REST create and edit routes save through Setting::save(). It did not
 * clear the settings cache, so every process kept the old value until its
 * cache entry expired: a PUT that set FOG_API_AUTH_FAIL_LIMIT to 0 answered
 * 200, and requests still used the old limit for 20 to 45 seconds. The FOG
 * Settings page already clears the cache after its write.
 *
 * This drives the real Setting::save() against a real server. It warms the
 * cache with getSetting(), saves a new value, then checks the same process
 * reads the new value and that the cross-process flush signal (the
 * .settings_cache_flush file, whose mtime other processes compare against
 * their cached entries) was raised. A save that fails must raise nothing.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_setting_flush_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/setting-save-flushes-cache-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\Setting;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP setting save flushes cache DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('setting-save-flushes-cache-db');

$database = 'fog_setting_flush_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$admin = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$admin = null;

$pdo = new \PDO(
    $dsn . ';dbname=' . $database,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
);
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});

// Every table from the manifest, none by hand.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
$db = new PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

$key = 'FOG_TEST_FLUSH_KEY';
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`, `settingDesc`, `settingCategory`)"
    . " VALUES ('$key', 'old', 'test', 'Test')"
);
$id = (int)$pdo->query("SELECT `settingID` FROM `globalSettings` WHERE `settingKey` = '$key'")
    ->fetchColumn();

$flushFile = FOG_CACHE_DIR . DS . '.settings_cache_flush';

$t = new FogChecks();
$t->check('premise: the row was seeded', $id > 0);
$t->check('premise: no flush signal before the save', !is_file($flushFile));
$t->check('premise: getSetting() warms the cache with the old value', 'old' === FOGBase::getSetting($key));

$setting = new Setting($id);
$setting->set('value', 'new');
$t->check('premise: the save succeeded', false !== $setting->save());

$t->check(
    'the row holds the new value',
    'new' === (string)$pdo->query("SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = $id")
        ->fetchColumn()
);
$t->check('the cross-process flush signal was raised', is_file($flushFile));
$t->check('the same process reads the new value, not the cached one', 'new' === FOGBase::getSetting($key));

// The DebugSshKeys path returns through a second parent::save() call.
$keysName = FOG\Util\DebugSshKeys::SETTING;
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`, `settingDesc`, `settingCategory`)"
    . " VALUES ('$keysName', '', 'test', 'Test')"
);
$keysId = (int)$pdo->query("SELECT `settingID` FROM `globalSettings` WHERE `settingKey` = '$keysName'")
    ->fetchColumn();
$t->check('premise: getSetting() warms the keys setting', '' === FOGBase::getSetting($keysName));
@unlink($flushFile);
$keys = new Setting($keysId);
$keys->set('value', '');
$keys->set('description', 'edited');
$t->check('premise: the keys-setting save succeeded', false !== $keys->save());
$t->check('the keys-setting save raised the flush signal too', is_file($flushFile));

// ---- Web tier: the shared settings.cache.json --------------------------------
// The CLI never uses the shared file, so the checks above cannot reach
// _deleteSettingsCacheFile(). Turn the file cache on and reset this process's
// state so a getSetting() builds the file, as a web request does.
$cacheFile = FOG_CACHE_DIR . DS . 'settings.cache.json';
$resetCache = static function () {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', false);
};
FogTestHarness::setStatic('FOGBase', 'settingsFileCache', true);
$resetCache();
@unlink($flushFile);
@unlink($cacheFile);
$t->check('web: getSetting() reads the saved value', 'new' === FOGBase::getSetting($key));
$t->check('web premise: getSetting() wrote the shared cache file', is_file($cacheFile));

$web = new Setting($id);
$web->set('value', 'newer');
$t->check('web premise: the save succeeded', false !== $web->save());
$t->check('web: the save removed the shared cache file', !is_file($cacheFile));
$t->check('web: the same process reads the newest value', 'newer' === FOGBase::getSetting($key));

// Cross-process: another process flushed after this file was built.
// The file is dated 10 seconds back and the flush 5: a flush stamped in the
// future is ignored as planted (#2688), so the flush must be in the past.
$payload = json_decode((string)file_get_contents($cacheFile), true);
$payload['ts'] = time() - 10;
file_put_contents($cacheFile, json_encode($payload));
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = 'other' WHERE `settingID` = $id");
$resetCache();
touch($flushFile, time() - 5);
$t->check(
    'web: a flush newer than the file makes a request re-read',
    'other' === FOGBase::getSetting($key)
);

// The flush signal is whole seconds. A file built in the flush's own second
// may have raced the write, so an equal second is stale.
$payload = json_decode((string)file_get_contents($cacheFile), true);
$builtAt = (int)$payload['ts'];
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = 'sameSecond' WHERE `settingID` = $id");
$resetCache();
touch($flushFile, $builtAt);
$t->check(
    'web: a flush in the same second as the file makes a request re-read',
    'sameSecond' === FOGBase::getSetting($key)
);

// Daemon path: no shared file, a long-lived in-memory entry, per-entry check.
FogTestHarness::setStatic('FOGBase', 'settingsFileCache', false);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = 'daemon' WHERE `settingID` = $id");
$at = time() - 2;
$seed = static function () use ($key, $at) {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [$key => ['value' => 'held', 'ts' => $at]]);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', false);
};
$seed();
touch($flushFile, $at - 1);
$t->check('daemon: an entry newer than the flush is kept', 'held' === FOGBase::getSetting($key));
$seed();
touch($flushFile, $at);
$t->check(
    'daemon: an entry read in the flush\'s own second is re-read',
    'daemon' === FOGBase::getSetting($key)
);
$seed();
touch($flushFile, $at + 1);
$t->check('daemon: an entry older than the flush is re-read', 'daemon' === FOGBase::getSetting($key));
$resetCache();
@unlink($flushFile);
@unlink($cacheFile);

// A failed save raises nothing. The server refuses the UPDATE.
@unlink($flushFile);
$pdo->exec(
    "CREATE TRIGGER `refuse_update` BEFORE UPDATE ON `globalSettings` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test trigger'"
);
$failing = new Setting($id);
$failing->set('value', 'refused');
$t->check('premise: the save failed', !$failing->save());
$t->check('a failed save raises no flush signal', !is_file($flushFile));

$t->finish();
