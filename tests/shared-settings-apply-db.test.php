<?php
/**
 * Compare and apply shared settings, page to database.
 *
 * tests/shared-settings.test.php covers the rules without a database. The
 * apply runs inside PDODB::transaction() with one savepoint per setting, so
 * only a real server shows whether that savepoint is still there when the
 * page releases it, or rolls one setting back.
 *
 * The real page on a real database; the source server's answers are made here.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/shared-settings-apply-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP shared settings apply DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/api-write-safety-db.php';

// Before boot, so init.php's own default does not take the name.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-ssa-key-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
mkdir($keyRoot . '/secrets', 0700, true);
file_put_contents($keyRoot . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
register_shutdown_function(static function () use ($keyRoot) {
    @unlink($keyRoot . '/secrets/remote.key');
    @rmdir($keyRoot . '/secrets');
    @rmdir($keyRoot);
});
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Audit\Audit;
use FOG\Items\User;
use FOG\Service\ImagePull;

$ctx = rpfBoot('ssapply');
// RspPage extends a FOG class: declared after boot.
require_once __DIR__ . '/lib/remote-server-page-classes.php';
$t = new FogChecks();
$pdo = $ctx['pdo'];
$world = $ctx['world'];
$pin = str_repeat('A', 43) . '=';

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
    . "`ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`) VALUES ('master1', '1', 1, ?, ?, '10.254.254.1', '1', 'u', 'p')"
)->execute([$ctx['root'], $ctx['root']]);
FogTestHarness::setStatic('FOGBase', 'ips', ['10.254.254.1']);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

$local = [
    'FOG_OTHER_TAG_1_LABEL' => 'old one',
    'FOG_OTHER_TAG_2_LABEL' => 'old two',
    'FOG_WEB_BRAND_TEXT' => 'old brand'
];
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` IN ('" . implode("','", array_keys($local)) . "')");
$add = $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`) VALUES (?, ?, ?)');
foreach ($local as $key => $value) {
    $add->execute([$key, 'd', $value]);
}
// What the source holds. An object, so the fetcher sees each new set.
$remote = new \ArrayObject();
ImagePull::$fetcher = function ($url, $options, $onBody) use ($world, $remote) {
    if ('/imagetransfer/settings' !== substr((string)parse_url($url, PHP_URL_PATH), -23)) {
        return $world->handle($url, $options, $onBody);
    }
    $settings = [];
    foreach ($remote as $key => $value) {
        $settings[] = ['key' => $key, 'type' => 'string', 'value' => $value];
    }
    $onBody((string)json_encode(['format' => 1, 'fogVersion' => '1.9.0', 'settings' => $settings]), 200);
    return ['status' => 200, 'error' => '', 'errno' => 0, 'headers' => []];
};

$call = function (string $method, array $post = [], array $get = []) {
    efdRequest('remoteserver', '', $post);
    $_GET = $get;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $GLOBALS['filter_input_fixture'][INPUT_GET] = $get;
    $_SERVER['REQUEST_METHOD'] = $get ? 'GET' : 'POST';
    ob_start();
    try {
        (new RspPage())->{$method}();
        return [0, []];
    } catch (RspSent $sent) {
        return [$sent->status, $sent->body];
    } finally {
        ob_end_clean();
    }
};
$stored = function () use ($pdo, $local) {
    $rows = $pdo->query('SELECT settingKey, settingValue FROM globalSettings')->fetchAll(\PDO::FETCH_KEY_PAIR);
    return array_values(array_intersect_key(array_merge($local, $rows), $local));
};
// Compares, then applies $keys: status, body, and the setting rows of the audit.
$apply = function (array $keys) use ($call, $pdo) {
    list($status, $body) = $call('compareSharedSettings', [], ['id' => 1]);
    if (200 !== $status) {
        return [$status, $body, 0];
    }
    // The header row the permission gate writes for a request.
    $audit = Audit::record(['type' => 'remoteserver.applysharedsettings', 'permission' => 'settings.edit']);
    $id = is_object($audit) ? (int)$audit->get('id') : 0;
    list($status, $body) = $call('applySharedSettingsPost', ['id' => 1, 'preview' => $body['preview'], 'keys' => $keys]);
    $rows = $pdo->query("SELECT COUNT(*) FROM auditChange WHERE acAuditID = $id AND acSubjectType = 'setting'");
    return [$status, $body, (int)$rows->fetchColumn()];
};

RspPage::$pin = $pin;
$world->listStatus = 200;
list($a) = $call('addserverPost', ['name' => 'src', 'url' => 'https://src.example.test/fog', 'groupid' => 1]);
list($b) = $call('confirmpinPost', ['id' => 1, 'pin' => $pin]);
list($c) = $call('settokenPost', ['id' => 1, 'token' => RPF_API_TOKEN]);
$t->check("the source is ready ($a $b $c)", [202, 202, 202] === [$a, $b, $c]);

// ------------------------------------------------------------ one setting

$remote->exchangeArray(['FOG_OTHER_TAG_1_LABEL' => 'new one']);
list($status, $body, $changes) = $apply(['FOG_OTHER_TAG_1_LABEL']);
$t->check('one setting: applied (' . $status . ' ' . json_encode($body) . ')', 200 === $status);
$t->check('one setting: stored', ['new one', 'old two', 'old brand'] === $stored());
$t->check('one setting: its change is in the audit', 1 === $changes);

// ------------------------------------------- one of three cannot be saved

$pdo->exec(
    'CREATE TRIGGER gs_bu BEFORE UPDATE ON globalSettings FOR EACH ROW BEGIN'
    . " IF NEW.settingValue = 'refused' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
);
$remote->exchangeArray([
    'FOG_OTHER_TAG_1_LABEL' => 'newer one',
    'FOG_OTHER_TAG_2_LABEL' => 'refused',
    'FOG_WEB_BRAND_TEXT' => 'new brand'
]);
list($status, $body, $changes) = $apply(array_keys($remote->getArrayCopy()));
$t->check('one of three fails: the answer names it (' . $status . ' ' . json_encode($body) . ')', 200 === $status
    && 'Failed to save and audit the setting.' === ($body['results']['FOG_OTHER_TAG_2_LABEL'] ?? '')
    && 'Applied' === ($body['results']['FOG_WEB_BRAND_TEXT'] ?? ''));
$t->check('one of three fails: the others are stored', ['newer one', 'old two', 'new brand'] === $stored());
$t->check('one of three fails: two changes in the audit', 2 === $changes);

$t->finish();
