<?php
/**
 * A fresh plugin install ends with its sealed column widened and sealed (#3156).
 *
 * installdb() runs while the plugin's installed flag is still 0, and the
 * sweep reads only installed plugins, so the sweep at the end of installdb()
 * skips a fresh install. The install route writes installed=1 after that and
 * must sweep again. A fresh directorygroups install is the real case: its
 * schema step seeds ddBindPwd from the settings as plain text, and ddJoinPwd
 * is a VARCHAR(255).
 *
 * This runs the real install route, Route::pluginInstall(), on a fixture
 * plugin whose schema() creates a VARCHAR(255) sealed column and seeds a
 * plain value. The route ends the request, so the checks run in a shutdown
 * function. It asserts, after the route:
 *
 *   - the plugin counts as installed;
 *   - the column is TEXT;
 *   - the seeded value is sealed and opens to the plain value.
 *
 * On a tree where the route does not sweep after installed=1, the column
 * stays a VARCHAR and the value stays plain, so this test fails there.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The rig makes the scratch database, named per run with getmypid(), and
 * drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/stored-secret-plugin-install-db.test.php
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

use FOG\Router\Route;
use FOG\Util\StoredSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP stored secret plugin install DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$work = (string)tempnam(sys_get_temp_dir(), 'fog-stored-install-');
unlink($work);
$keyRoot = $work . '/pki';
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
$plugRoot = $work . '/plugins';
$base = $plugRoot . '/installfix/src';
mkdir($keyDir, 0700, true);
mkdir($base . '/Items', 0755, true);
mkdir($base . '/Managers', 0755, true);
mkdir($plugRoot . '/installfix/config', 0755, true);
file_put_contents(
    $plugRoot . '/installfix/config/plugin.config.php',
    "<?php\n\$fog_plugin = ['name' => 'installfix', 'description' => 'fixture'];\n"
);
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
define('FOG_PKI_DIR', $keyRoot);
define('FOG_PLUGIN_DIR', $plugRoot);
file_put_contents(
    $base . '/Items/Installfix.php',
    "<?php\nnamespace FOG\\Plugins\\Installfix\\Items;\n"
    . "class Installfix extends \\FOG\\Base\\FOGController\n{\n"
    . "    protected \$databaseTable = 'installfix';\n"
    . "    protected \$databaseFields = ['id' => 'ifID', 'secret' => 'ifSecret'];\n"
    . "    protected \$sealedFields = ['secret'];\n}\n"
);
file_put_contents(
    $base . '/Managers/InstallfixManager.php',
    "<?php\nnamespace FOG\\Plugins\\Installfix\\Managers;\n"
    . "class InstallfixManager extends \\FOG\\Base\\FOGManagerController\n{\n"
    . "    public \$tablename = 'installfix';\n"
    . "    public function schema()\n    {\n        return [\n"
    . "            'CREATE TABLE IF NOT EXISTS `installfix` (`ifID` INT NOT NULL AUTO_INCREMENT,"
    . " `ifSecret` VARCHAR(255) NOT NULL, PRIMARY KEY (`ifID`))',\n"
    . "            \"INSERT INTO `installfix` (`ifSecret`) VALUES ('seeded-plain')\",\n"
    . "        ];\n    }\n}\n"
);
register_shutdown_function(function () use ($work, $keyFile, $keyDir, $keyRoot, $base, $plugRoot) {
    foreach ([$base . '/Items/Installfix.php', $base . '/Managers/InstallfixManager.php',
        $plugRoot . '/installfix/config/plugin.config.php', $keyFile] as $f) {
        @unlink($f);
    }
    foreach ([$base . '/Items', $base . '/Managers', $base, $plugRoot . '/installfix/config',
        dirname($base), $plugRoot, $keyDir, $keyRoot, $work] as $d) {
        @rmdir($d);
    }
});

require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('stinstall');
$t = new FogChecks();
$raw = function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $value = $st->fetchColumn();
    $st->closeCursor();
    return $value;
};

$pdo->exec(
    "INSERT INTO plugins (pName, pDescription, pVersion, pState, pInstalled, pLocation)"
    . " VALUES ('installfix', 'x', '1', '', '', " . $pdo->quote($plugRoot . '/installfix') . ')'
);
$id = (int)$raw("SELECT pID FROM plugins WHERE pName = 'installfix'");
StoredSecret::useCanary('');

// The route sends its response and ends the request. With a getX() wrapper
// on the stack, sendResponse() throws instead (Route::$_rethrowDepth), so the
// route returns control here.
FogTestHarness::setStatic(Route::class, '_rethrowDepth', 1);
try {
    Route::pluginInstall($id);
} catch (\Throwable $e) {
    // The answer reaches here as an exception. The checks below read the
    // database, which is what the route did.
}
FogTestHarness::setStatic(Route::class, '_rethrowDepth', 0);
call_user_func(function () use ($t, $raw, $id) {
    // The web Install button is the other path. Its page needs a session and
    // a request, so it is pinned by order in the source: the sweep follows the
    // update that writes installed=1.
    $page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/PluginManagement.php');
    $wrote = strpos($page, "_('Install plugins failed!')");
    $sweep = strpos($page, 'StoredSecret::sweepQuietly(', (int)$wrote);
    $t->check(
        'the install page sweeps after it writes installed=1',
        false !== $wrote && false !== $sweep && $sweep > $wrote
    );
    $t->check(
        'the plugin counts as installed',
        '1' === (string)$raw('SELECT pInstalled FROM plugins WHERE pID = ?', [$id])
    );
    $type = strtolower((string)$raw(
        'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
        . " AND TABLE_NAME = 'installfix' AND COLUMN_NAME = 'ifSecret'"
    ));
    $t->check('the sealed column was widened to text', 'text' === $type);
    $stored = (string)$raw("SELECT ifSecret FROM installfix WHERE ifID = 1");
    $t->check('the seeded value is sealed', StoredSecret::isSealed($stored));
    $t->check('and it opens to the plain value', 'seeded-plain' === StoredSecret::open($stored));
    $t->finish();
});
