<?php
/**
 * The node read views hold no secret, and the settings allowlist is complete
 * (#2998, ADR 0063). No database.
 *
 *   1. No allowlisted setting matches a secret name: Route::SENSITIVE_SETTING_PATTERN,
 *      Route::$sensitiveSettings, or /KEY|CIPHER|PASS|SECRET|TOKEN/.
 *   2. Every setting that node code reads by a literal name is allowlisted, held
 *      back with a reason, or read only by a master-only service (listed here
 *      with the reason).
 *   3. Every column of a listed table whose name looks like a secret is masked
 *      or exempt with a reason, and every exemption names a real column.
 *   4. Every masked column is a real column.
 *
 * Usage: php tests/node-read-allowlist.test.php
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

$root = dirname(__DIR__);
require_once $root . '/packages/web/src/Db/NodeReadSchema.php';

use FOG\Db\NodeReadSchema as N;

$fails = [];
// Read through constant() so the lists are plain arrays to the analyzer.
$consts = (new \ReflectionClass(N::class))->getConstants();
$settingsList = (array)$consts['SETTINGS'];
$heldList = (array)$consts['HELD'];
$tablesList = (array)$consts['TABLES'];
$maskList = (array)$consts['MASK'];
$exemptList = (array)$consts['EXEMPT'];

// 1. The allowlist holds no secret name.
$routeSrc = (string)file_get_contents($root . '/packages/web/src/Router/Route.php');
$pattern = '#(PASSWORD|PASSWD|PWD|SECRET|TOKEN)#i';
if (!preg_match("#const SENSITIVE_SETTING_PATTERN = '" . preg_quote($pattern, '#') . "';#", $routeSrc)) {
    $fails[] = 'Route::SENSITIVE_SETTING_PATTERN changed; point this test at the new pattern';
}
preg_match('#public static \$sensitiveSettings = \[(.*?)\];#s', $routeSrc, $sm);
preg_match_all("#'([A-Z0-9_]+)'#", $sm[1] ?? '', $sk);
// Names that match KEY and are not secrets: the keyboard layout and the iPXE hot
// key sequence of the boot menu, and the switch that reads the product key from
// the BIOS during quick registration (a flag, not a key).
$keyNotSecret = ['FOG_KEYMAP', 'FOG_KEY_SEQUENCE', 'FOG_QUICKREG_PROD_KEY_BIOS'];
foreach ($settingsList as $key) {
    if (1 === preg_match($pattern, $key) || in_array($key, $sk[1], true)
        || (1 === preg_match('/KEY|CIPHER|PASS|SECRET|TOKEN/', $key) && !in_array($key, $keyNotSecret, true))
    ) {
        $fails[] = "the allowlist holds a secret-looking setting: $key";
    }
}
if (count($sk[1]) < 1) {
    $fails[] = 'cannot read Route::$sensitiveSettings';
}
foreach ($heldList as $key => $why) {
    if (in_array($key, $settingsList, true)) {
        $fails[] = "$key is held back and allowlisted";
    }
    if ('' === trim($why)) {
        $fails[] = "$key is held back with no reason";
    }
}

// 2. The settings that node code reads by name.
// Read only by a service that exits on a node install (FOGService::$masterOnly),
// or by the main server's web tier.
$masterOnly = [
    'FILEDELETEQUEUEGLOBALENABLED' => 'FileDeleter, master only',
    'FOG_HOSTKEY_ALLOWED_SOURCES' => 'FosSecretsEndpoint, an endpoint of the main server',
    'FOG_FOS_SECRETS_REQUIRE_BOOT_IP' => 'TaskBootArm, a boot arm of the main server',
    'FOG_PLUGINSYS_ENABLED' => 'PluginRunner, master only',
    'FOG_VLAN_CONFIRM_SECONDS' => 'NetworkServiceRunner, master only',
    'PINGHOSTGLOBALENABLED' => 'PingHosts, master only',
    'PLUGINRUNNERGLOBALENABLED' => 'PluginRunner, master only',
    'RETENTIONGLOBALENABLED' => 'RetentionRunner, master only',
    'WEBHOOKSENDERGLOBALENABLED' => 'WebhookSender, master only',
];
$files = [];
foreach ([
    $root . '/packages/service',
    $root . '/packages/web/src/Service',
    $root . '/packages/web/src/Net',
    // The PXE boot menu runs on a node (service/ipxe/boot.php).
    $root . '/packages/web/src/Boot',
    $root . '/packages/web/service/ipxe',
    // The task a booting host gets is made and read on a node.
    $root . '/packages/web/src/TaskHandling',
] as $dir) {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ('php' === $f->getExtension()) {
            $files[] = $f->getPathname();
        }
    }
}
$files[] = $root . '/packages/web/service/content.php';
$files[] = $root . '/packages/web/src/Agent/Snapins.php';
$read = [];
foreach ($files as $file) {
    if (preg_match_all('#(?:getSetting|getGlobalSetting)\(\s*[\'"]([A-Z0-9_]+)[\'"]#', (string)file_get_contents($file), $m)) {
        foreach ($m[1] as $key) {
            $read[$key][] = basename($file);
        }
    }
}
if (count($read) < 20) {
    $fails[] = 'only ' . count($read) . ' literal settings found in the node-run files; the extraction is broken';
}
foreach ($read as $key => $where) {
    if (in_array($key, $settingsList, true) || isset($heldList[$key]) || isset($masterOnly[$key])) {
        continue;
    }
    $fails[] = "node code reads $key (" . implode(', ', array_unique($where)) . ') and the node view does not hold it';
}
foreach ($masterOnly as $key => $why) {
    if (in_array($key, $settingsList, true)) {
        $fails[] = "$key is listed as master only and allowlisted";
    }
}

// 3 and 4. The columns.
$manifest = require $root . '/packages/web/commons/schema-expected.php';
foreach (array_keys($tablesList) as $table) {
    if (!isset($manifest['tables'][$table])) {
        continue;
    }
    $create = (string)preg_replace('/, `/', ",\n`", $manifest['tables'][$table]['create']);
    preg_match_all('/^\s*`([A-Za-z0-9_]+)`/m', $create, $cm);
    foreach ($cm[1] as $col) {
        if (1 === preg_match(N::SECRET_PATTERN, $col) && !N::masked($table, $col) && !isset($exemptList["$table.$col"])) {
            $fails[] = "$table.$col looks like a secret and is neither masked nor exempt";
        }
    }
    foreach ((array)($maskList[$table] ?? []) as $col) {
        if (!in_array($col, $cm[1], true)) {
            $fails[] = "MASK names $table.$col, which is not a column";
        }
    }
}
foreach ($maskList as $table => $cols) {
    if (!isset($tablesList[$table])) {
        $fails[] = "MASK names $table, which is not a listed table";
    }
}
foreach ($exemptList as $name => $why) {
    list($table, $col) = explode('.', $name, 2) + [1 => ''];
    if (!isset($manifest['tables'][$table]) || false === strpos($manifest['tables'][$table]['create'], '`' . $col . '`')) {
        $fails[] = "EXEMPT names $name, which is not a column";
    }
    if ('' === trim($why)) {
        $fails[] = "EXEMPT $name has no reason";
    }
}
foreach (['nfsGroupMembers' => ['ngmPass', 'ngmKey'], 'hosts' => ['hostADPass', 'hostProductKey', 'hostSecToken', 'hostPubKey']] as $table => $cols) {
    foreach ($cols as $col) {
        if (!N::masked($table, $col)) {
            $fails[] = "$table.$col is not masked";
        }
    }
}
// A storage node serves the iPXE task boot and reads globalSettings through
// the node view. A setting the task kernel line reads but the view hides
// reads as unset there, so an admin's choice is silently ignored for every
// host that boots from a node. Every name in taskKernelArgs()'s
// $serviceNames must be on the allowlist.
$bootSrc = (string)file_get_contents($root . '/packages/web/src/Boot/BootMenuBase.php');
if (!preg_match('#\$serviceNames = \[(.*?)\];#s', $bootSrc, $bm)) {
    $fails[] = 'BootMenuBase $serviceNames not found; point this test at the task kernel-line settings';
} else {
    preg_match_all("#'([A-Z0-9_]+)'#", $bm[1], $bk);
    foreach ($bk[1] as $key) {
        if (!in_array($key, $settingsList, true)) {
            $fails[] = "the task kernel line reads $key, but the node view does not allow it";
        }
    }
}
if (isset($tablesList['users']) || isset($tablesList['apiTokens']) || isset($tablesList['roles'])) {
    $fails[] = 'a credential table (users, apiTokens, roles) is in the node view list';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo 'ok: the allowlist holds no secret, ' . count($read) . " settings are accounted for, and every secret-looking column is masked or exempt\n";
exit(0);
