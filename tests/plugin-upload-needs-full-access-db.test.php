<?php
/**
 * Only a user with full access uploads a plugin archive.
 *
 * Both steps, the staging and the commit, include the manifest of the plugin,
 * which is PHP. So the check runs before the archive is unpacked. The pages
 * need a real HTTP upload (is_uploaded_file()), so this drives the two model
 * methods they call, against a real database for the audit row.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/plugin-upload-needs-full-access-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Plugin;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP plugin upload needs full access: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('plugin_upload');
$t = new FogChecks();

$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'access.inline' AND `alPermission` = '*'"
    )->fetchColumn();
};
/** The code a call is refused with, or what it answered. */
$try = static function (callable $call) {
    try {
        return $call();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
};

// A plugin whose manifest leaves a mark when it runs.
$scratch = sys_get_temp_dir() . '/fog-plugin-upload-' . getmypid();
$mark = $scratch . '/ran';
mkdir($scratch . '/tree/zzprobe/config', 0700, true);
file_put_contents(
    $scratch . '/tree/zzprobe/config/plugin.config.php',
    "<?php\ntouch(" . var_export($mark, true) . ");\n\$fog_plugin = ['name' => 'zzprobe'];\n"
);
$tar = new \PharData($scratch . '/zzprobe.tar');
$tar->buildFromDirectory($scratch . '/tree');
$tar->compress(\Phar::GZ);
unset($tar);
$archive = $scratch . '/zzprobe.tar.gz';
$stage = static function () use ($archive) {
    return Plugin::stageArchive($archive, 'zzprobe.tar.gz');
};
$staged = static function () {
    return (array)glob(Plugin::stagingRoot() . '*', GLOB_ONLYDIR);
};
if (!is_dir(FOG_PLUGIN_DIR)) {
    mkdir(FOG_PLUGIN_DIR, 0700, true);
}

$as('plugin.view,plugin.install,plugin.edit,plugin.create');
$got = $try($stage);
$t->check('an upload by a plugin.install holder is 403, got ' . json_encode($got), 403 === $got);
$t->check('nothing is unpacked and the manifest does not run', [] === $staged() && !file_exists($mark));
$t->check('the refusal is audited', 1 === $denied());

$as('*');
$got = $try($stage);
$token = is_array($got) ? (string)($got['token'] ?? '') : '';
$t->check('an upload with full access is staged, got ' . json_encode($got), 32 === strlen($token) && file_exists($mark));

unlink($mark);
$commit = static function () use ($token) {
    return Plugin::commitStaged($token);
};
$as('plugin.install');
$got = $try($commit);
$t->check(
    'the commit by a plugin.install holder is 403 and moves nothing, got ' . json_encode($got),
    403 === $got && !file_exists($mark) && !is_dir(FOG_PLUGIN_DIR . '/zzprobe') && 2 === $denied()
);
$as('*');
$got = $try($commit);
$t->check(
    'the commit with full access lands the plugin, got ' . json_encode($got),
    is_array($got) && 'zzprobe' === ($got['name'] ?? '') && is_dir(FOG_PLUGIN_DIR . '/zzprobe')
);

$rm = static function ($path) use (&$rm) {
    foreach (array_diff((array)scandir($path), ['.', '..']) as $entry) {
        is_dir("$path/$entry") ? $rm("$path/$entry") : unlink("$path/$entry");
    }
    rmdir($path);
};
$rm(FOG_PLUGIN_DIR . '/zzprobe');
$rm($scratch);

$t->finish();
