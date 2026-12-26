<?php
/**
 * Universal search finds settings by their category, against a real database.
 *
 * Typing a category ("Rebranding") lists every setting in it. A category is
 * not a secret, so a credential setting it matches is listed by its key, as
 * a key match already lists it. A credential that matches ONLY on its value
 * is still dropped (tests/search-no-value-match.test.php pins that rule in
 * the source; this checks it still holds with the category arm added).
 *
 * The FOG Settings page filter matches the category in the browser
 * (fog.about.settings.js applySearch()); a source check below pins that.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   php tests/unisearch-setting-category-db.test.php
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

use FOG\Db\PDODB;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP unisearch setting category DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('unisearch-setting-category-db');
$t = new FogChecks();

$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$opts = [
    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    \PDO::ATTR_EMULATE_PREPARES => false,
    \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
];
$u = false === $user ? 'root' : $user;
$p = false === $pass ? '' : $pass;
$database = 'fog_unisetcat_' . getmypid();
$admin = new \PDO($dsn, $u, $p, $opts);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
register_shutdown_function(static function () use ($admin, $database) {
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
});
$pdo = new \PDO($dsn . ';dbname=' . $database, $u, $p, $opts);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['globalSettings']['create']));

// Three rebranding settings (one of them a credential by its key), one
// setting elsewhere, and a credential elsewhere whose VALUE holds the term.
$rows = [
    ['FOG_COMPANY_NAME', 'Rebranding', 'Acme'],
    ['FOG_COMPANY_COLOR', 'Rebranding', 'ff0000'],
    ['FOG_REBRAND_TEST_PASSWORD', 'Rebranding', 'secret-x'],
    ['FOG_TFTP_HOST', 'TFTP Server', '10.0.0.1'],
    ['FOG_OTHER_TEST_PASSWORD', 'Other', 'my-rebranding-pass'],
];
$ins = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`,`settingCategory`,`settingValue`,`settingDesc`)'
    . " VALUES (?,?,?,'')"
);
foreach ($rows as $r) {
    $ins->execute($r);
}

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$names = static function (string $term): array {
    $found = FogTestHarness::callStatic('RouteListing', '_searchRows', ['setting', $term, 0]);
    $out = array_map(static function ($r) {
        return $r['name'];
    }, (array)$found);
    sort($out);
    return $out;
};

$got = $names('Rebranding');
$t->check(
    '"Rebranding" lists every setting in the Rebranding category: ' . json_encode($got),
    ['FOG_COMPANY_COLOR', 'FOG_COMPANY_NAME', 'FOG_REBRAND_TEST_PASSWORD'] === $got
);
$t->check(
    'the category match is not case sensitive',
    $got === $names('rebranding')
);
$t->check(
    'a credential that matches only on its value stays dropped',
    !in_array('FOG_OTHER_TEST_PASSWORD', $got, true)
);
$t->check(
    'a category term finds nothing outside its category',
    !in_array('FOG_TFTP_HOST', $got, true)
);
$t->check(
    'a part of a category name matches, as a key match does',
    ['FOG_TFTP_HOST'] === $names('TFTP Serv')
);

// The settings page filter matches the category name too.
$js = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/management/js/fog/about/fog.about.settings.js'
);
$t->check(
    'the FOG Settings page search matches the category name (data-cat)',
    false !== strpos($js, "\$panel.attr('data-cat')")
    && false !== strpos($js, 'catHit || hay.indexOf(term)')
);

$t->finish();
