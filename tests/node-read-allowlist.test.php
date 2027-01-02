<?php
/**
 * The node read views hold no secret, and the settings allowlist is complete
 * (#2998, ADR 0063). No database.
 *
 *   1. No allowlisted setting matches a secret name: Route::SENSITIVE_SETTING_PATTERN,
 *      Route::$sensitiveSettings, or /KEY|CIPHER|PASS|SECRET|TOKEN/.
 *   2. Every setting that node code reads is allowlisted, held back with a
 *      reason, or read on the main server only (listed here with the reason).
 *      A setting counts as read when its name, as the schema knows it, is a
 *      string in the code: a list of keys, a constant and $sleeptime count
 *      too. The names a service builds (prefix and suffix, enabledSetting)
 *      come from the service's own definitions.
 *   2b. Every allowlisted name is a setting of the schema.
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
require_once __DIR__ . '/lib/route-source.php';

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
$routeSrc = fogRouteSource();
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

// 2. The settings that node code reads.
$web = $root . '/packages/web/';
$read = [];
$note = static function (string $key, string $where) use (&$read): void {
    $read[$key][$where] = $where;
};
// The setting names of the schema: every ('NAME', ... row of its steps, and
// every name a step renames a setting to.
$known = [];
foreach (array_merge(
    [$web . 'commons/schema.php', $web . 'commons/schema-named.php'],
    (array)glob($web . 'commons/schema-named/*.php')
) as $file) {
    $steps = (string)file_get_contents((string)$file);
    if (preg_match_all('#set\s*`settingKey`\s*=\s*[\'"\\\\]*([A-Z][A-Z0-9_]{5,})#i', $steps, $m)) {
        $known += array_fill_keys($m[1], true);
    }
    if (preg_match_all('#\(\s*[\'"\\\\]*([A-Z][A-Z0-9_]{5,})[\\\\\'"]+\s*,#', $steps, $m)) {
        $known += array_fill_keys($m[1], true);
    }
}
if (count($known) < 250) {
    $fails[] = 'only ' . count($known) . ' setting names found in the schema steps; the extraction is broken';
}

// 2a. The services, from their own definitions. A service of packages/service
// runs on a node unless its class says $masterOnly.
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-read-allowlist');
$services = [];
$mainFiles = [];
foreach ((array)glob($root . '/packages/service/FOG*/FOG*') as $daemon) {
    if (1 !== preg_match("#getClass\('(\w+)'\)->run\(\)#", (string)file_get_contents((string)$daemon), $m)) {
        $fails[] = basename((string)$daemon) . ' starts no service class this test can read';
        continue;
    }
    $class = new \ReflectionClass('FOG\\Service\\' . $m[1]);
    if (true === ($class->getDefaultProperties()['masterOnly'] ?? false)) {
        $mainFiles[(string)$class->getFileName()] = 'a master-only service';
        continue;
    }
    $services[$m[1]] = $class;
}
if (!isset($services['SyncReplicator'], $services['ImageVerify'], $services['MulticastManager'], $services['TaskScheduler'])) {
    $fails[] = 'the node services are ' . implode(', ', array_keys($services)) . '; the extraction is broken';
}
foreach ($services as $name => $class) {
    $sleep = (string)($class->getStaticPropertyValue('sleeptime', ''));
    '' === $sleep
        ? $fails[] = "$name names no \$sleeptime"
        : $note($sleep, $name);
    if (!$class->hasMethod('descriptors')) {
        continue;
    }
    // The settings of a descriptor service: its prefix with each suffix that
    // the class chain joins to it, and the enabledSetting of each pass.
    $service = $class->newInstanceWithoutConstructor();
    $call = static function (string $method) use ($class, $service) {
        $m = $class->getMethod($method);
        $m->setAccessible(true);
        return $m->invoke($service);
    };
    $suffixes = [];
    for ($c = $class; $c; $c = $c->getParentClass()) {
        preg_match_all(
            '#(?:_d\(\s*\'prefix\'\s*\)|\$prefix)\s*\.\s*\'([A-Z][A-Z0-9_]+)\'#',
            (string)file_get_contents((string)$c->getFileName()),
            $m
        );
        $suffixes = array_merge($suffixes, $m[1]);
    }
    if (count(array_unique($suffixes)) < 3) {
        $fails[] = "$name joins " . count(array_unique($suffixes)) . ' suffixes to its prefix; the extraction is broken';
    }
    $prefix = (string)$call('descriptor')['prefix'];
    foreach ($suffixes as $suffix) {
        $note($prefix . $suffix, $name);
    }
    foreach ($call('descriptors') as $desc) {
        if (!empty($desc['enabledSetting'])) {
            $note((string)$desc['enabledSetting'], $name);
        }
    }
}

// 2c. The names in the code that a node runs, and what that code calls.
$mainFiles += [
    // Descriptor base of the master-only item scanners.
    $web . 'src/Service/FOGItemScanner.php' => 'the base of master-only services',
    $web . 'src/Service/BootFileProbe.php' => 'the main server probes the boot files',
    $web . 'src/Boot/Registration.php' => 'FOS endpoints of the main server',
    $web . 'src/TaskHandling/TaskQueue.php' => 'FOS check-in and check-out, main server',
    $web . 'src/Net/FosSecretsEndpoint.php' => 'an endpoint of the main server',
    $web . 'src/Util/DebugSshKeys.php' => 'service/hostinfo.php, main server',
    $web . 'src/Util/BiosCredential.php' => 'host credential administration refuses the node before reading proxy settings',
    $web . 'src/Util/PasswordPolicy.php' => 'the password form of the web UI',
    $web . 'src/Util/FirmwareHold.php' => 'the FOS check-in, main server',
    // The pages of the web UI: no node serves a signed-in user.
    $web . 'src/Base/FOGPage.php' => 'the web UI',
    $web . 'src/Base/FOGPageRender.php' => 'the web UI',
    $web . 'src/Base/Page.php' => 'the web UI',
    $web . 'src/Util/Notices.php' => 'the web UI',
    $web . 'src/Items/User.php' => 'the web UI',
    $web . 'src/Items/APIToken.php' => 'the REST API',
    $web . 'src/Items/OAuthClient.php' => 'the REST API',
    $web . 'src/Items/Schema.php' => 'the schema steps',
    $web . 'src/Items/Setting.php' => 'the save of a setting',
    // Each service names its own setting in its own file, which is scanned.
    $web . 'src/Util/ServiceLog.php' => 'the list of default log names; it reads no setting',
    $web . 'src/Items/BootPin.php' => 'a PIN is made in the web UI and checked on the main server',
    $web . 'src/Util/ImageEngineChange.php' => 'the image page and the API, main server',
    $web . 'src/Util/ImageEngineJob.php' => 'the image page, the API and the FOGFileDeleter service, main server',
];
// Settings of a file that a node does run, read on a path of the main server.
$masterOnly = [
    'FOG_HOSTKEY_ALLOWED_SOURCES' => 'FOGBase::hostKeySourceAllowed(), asked by the host key endpoints of the main server',
    'FOG_FOS_SECRETS_REQUIRE_BOOT_IP' => 'TaskBootArm, a boot arm of the main server',
    'FOG_CHECKIN_TIMEOUT' => 'Task, the queue position of a FOS check-in',
    'FOG_SNAPIN_LIMIT' => 'Host::addSnapin(), a write of the main server',
    'FOG_CLIENT_AUTOLOGOFF_MIN' => 'Host, the auto log off time the agent API answers',
    'FOG_FIRMWARECACHE_NODES' => 'FirmwareCache::hostinfoFields(), service/hostinfo.php of the main server',
    'FOG_FIRMWARE_MAINTENANCE_HOSTS' => 'Host maintenance reservation and expiry run on the main server',
    'FOG_FIRMWARE_MAINTENANCE_SITE' => 'The main server resolves the site for maintenance reservations',
    'FOG_FIRMWARE_MAINTENANCE_INVENTORY' => 'Admission runs only on the main server',
    'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY' => 'Admission and metadata delivery run on the main server',
    'FOG_FIRMWARE_MAINTENANCE_UPDATE' => 'Temporary update admission and grants run on the main server',
];
$files = [];
foreach ([
    'packages/service',
    'packages/web/src/Service',
    'packages/web/src/Net',
    // The PXE boot menu runs on a node (service/ipxe/boot.php).
    'packages/web/src/Boot',
    'packages/web/service/ipxe',
    // The task a booting host gets is made and read on a node.
    'packages/web/src/TaskHandling',
    // What the services call.
    'packages/web/src/Base',
    'packages/web/src/Db',
    'packages/web/src/Items',
    'packages/web/src/Managers',
    'packages/web/src/Util',
] as $dir) {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        // A daemon has no extension.
        if (in_array($f->getExtension(), ['php', ''], true)) {
            $files[] = $f->getPathname();
        }
    }
}
$files[] = $web . 'service/content.php';
$files[] = $web . 'src/Agent/Snapins.php';
$files[] = $web . 'src/Agent/SoftwareCache.php';
foreach ($mainFiles as $file => $why) {
    if (!in_array($file, $files, true)) {
        $fails[] = "$file is listed as main server only and is not a file of the scan";
    }
}
foreach ($files as $file) {
    // The lists of this check itself, and the schema engine.
    if (isset($mainFiles[$file]) || 'NodeReadSchema.php' === basename($file)) {
        continue;
    }
    $src = (string)file_get_contents($file);
    foreach (token_get_all($src) as $token) {
        $name = is_array($token) && T_CONSTANT_ENCAPSED_STRING === $token[0] ? trim($token[1], '\'"') : '';
        if (isset($known[$name])) {
            $note($name, basename($file));
        }
    }
    // A name that is not in the schema counts when getSetting() gets it.
    if (preg_match_all('#(?:getSetting|getGlobalSetting)\(\s*[\'"]([A-Z0-9_]+)[\'"]\s*\)#', $src, $m)) {
        foreach ($m[1] as $key) {
            $note($key, basename($file));
        }
    }
    // A name joined from parts is one that this scan cannot see: only the
    // descriptor services may do it, and 2a reads those.
    $code = '';
    foreach (token_get_all($src) as $token) {
        $code .= is_array($token)
            ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1])
            : $token;
    }
    if ('FOGReplicator.php' !== basename($file)
        && 1 === preg_match('#getSetting\(\s*\[?[^;)]*?\.\s*[\'"][A-Z0-9_]+[\'"]#', $code, $m)
    ) {
        $fails[] = basename($file) . ' builds a setting name from parts: ' . $m[0];
    }
}
if (count($read) < 80) {
    $fails[] = 'only ' . count($read) . ' settings found in the node-run code; the extraction is broken';
}
foreach ($read as $key => $where) {
    if (in_array($key, $settingsList, true) || isset($heldList[$key]) || isset($masterOnly[$key])) {
        continue;
    }
    $fails[] = "node code reads $key (" . implode(', ', $where) . ') and the node view does not hold it';
}
foreach ($masterOnly as $key => $why) {
    if (in_array($key, $settingsList, true)) {
        $fails[] = "$key is listed as master only and allowlisted";
    }
    if (!isset($read[$key])) {
        $fails[] = "$key is listed as master only and no code reads it";
    }
}

// 2b. A name that no schema step makes is a wrong name.
foreach ($settingsList as $key) {
    if (!isset($known[$key])) {
        $fails[] = "the allowlist names $key, which is no setting of the schema";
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
// Read through reflection, so the list is a plain array to the analyzer.
$listed = (array)(new \ReflectionClass(N::class))->getConstants()['TABLES'];
if (!isset($listed['imageStorePlaces']) || isset($listed['imageStores'])) {
    $fails[] = 'A node reads which folders are attached to one store, and not the stores (#4248)';
}
foreach (['imageStorePlaces' => ['ispStoreID'], 'nfsGroupMembers' => ['ngmPass', 'ngmKey'],'hosts' => ['hostADPass', 'hostProductKey', 'hostSecToken', 'hostPubKey']] as $table => $cols) {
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
    FogTestHarness::verdict(1);
}
echo 'ok: the allowlist holds no secret, ' . count($read) . " settings are accounted for, and every secret-looking column is masked or exempt\n";
FogTestHarness::verdict(0);
