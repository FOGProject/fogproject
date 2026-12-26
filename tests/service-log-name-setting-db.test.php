<?php
/**
 * A service log name with a folder in it is refused where it is set (#3924).
 *
 * A service joins the value of its *LOGFILENAME setting to its log folder.
 * ServiceLog keeps a bad stored name out of the path. This checks the two
 * places that store one:
 *
 *  - the API, on both prefixes: an edit, a bulk edit and a create;
 *  - the save of the FOG Settings page.
 *
 * Each refusal names the setting and the rule, and writes nothing. A bad name
 * that is stored already blocks neither the other fields of its own row nor a
 * save of the page that sends it back.
 *
 * The API cases go through the real router, and the page cases through the
 * real settingsPost(), on a real scratch database.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/service-log-name-setting-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\FOGConfigurationPage;
use FOG\Router\OpenAPI;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP service log name setting: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the rules read.
$pdo->exec("SET SESSION sql_mode = ''");

/**
 * Puts the setting rows in place: a good name, a bad one, and another setting.
 *
 * @return void
 */
$seed = static function () use ($pdo) {
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingID` > 90000 OR `settingKey` LIKE '%LOGFILENAME'");
    $add = $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
        . " VALUES (?, ?, 'd', ?, 'FOG Linux Service Logs')"
    );
    $add->execute([90001, 'SCHEDULERLOGFILENAME', 'fogscheduler.log']);
    $add->execute([90002, 'PINGHOSTLOGFILENAME', '../stored.log']);
    $add->execute([90003, 'FOG_TEST_OTHER', 'one']);
};
$value = static function ($id) use ($pdo) {
    return $pdo->query('SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = ' . (int)$id)->fetchColumn();
};
$bad = ['../x', '/etc/x', 'sub/x.log', 'sub\\x.log', '', '.', '..', "x\ny.log"];

// ---- The API ----------------------------------------------------------------
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $call = static function ($method, $path, array $body) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, $method, $prefix . $path, json_encode($body));
    };
    $refused = static function (array $r) {
        return in_array($r['status'], [400, 422], true)
            && false !== strpos($r['body'], 'must be a plain file name');
    };
    $seed();
    foreach ($bad as $name) {
        $r = $call('PUT', '/setting/90001', ['value' => $name]);
        $t->check(
            "$prefix an edit refuses " . json_encode($name) . ": {$r['status']} " . substr($r['body'], 0, 200),
            $refused($r) && 'fogscheduler.log' === $value(90001)
        );
    }
    $r = $call('PUT', '/setting/join', ['ids' => [90003, 90001], 'value' => '../x']);
    $t->check(
        "$prefix a bulk edit refuses it for every row: {$r['status']} " . substr($r['body'], 0, 200),
        $refused($r) && 'fogscheduler.log' === $value(90001) && 'one' === $value(90003)
    );
    $r = $call('POST', '/setting', [
        'name' => 'newservicelogfilename', 'description' => 'd', 'category' => 'c', 'value' => '../x',
    ]);
    $t->check(
        "$prefix a create refuses it, in any case of the name: {$r['status']} " . substr($r['body'], 0, 200),
        $refused($r) && '0' === (string)$pdo->query(
            "SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'newservicelogfilename'"
        )->fetchColumn()
    );
    $r = $call('PUT', '/setting/90001', ['value' => 'mine.log']);
    $t->check("$prefix a plain name is stored: {$r['status']}", 200 === $r['status'] && 'mine.log' === $value(90001));
    $r = $call('PUT', '/setting/90002', ['description' => 'new' . $prefix]);
    $t->check(
        "$prefix a stored bad name does not block another field: {$r['status']}",
        200 === $r['status'] && '../stored.log' === $value(90002)
    );
    $r = $call('PUT', '/setting/90003', ['value' => '../x']);
    $t->check("$prefix another setting may hold a path: {$r['status']}", 200 === $r['status'] && '../x' === $value(90003));
}

// ---- The FOG Settings page ---------------------------------------------------
efdBind($pdo, $db);
FogTestHarness::setStatic('FOGBase', 'ajax', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
// settingsPost() calls the real checkAuthAndCSRF(), not the stub's.
$_SESSION['_csrf_token'] = 'sln-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'sln-token';
/** The page, with its answer captured (EfdPageStub). */
class SlnPage extends FOGConfigurationPage
{
    use EfdPageStub;
}
$post = static function (array $fields) {
    efdRequest('about', '', $fields);
    $_FILES = [];
    try {
        (new SlnPage())->settingsPost();
    } catch (EfdSent $e) {
        return ['status' => (int)$e->status, 'body' => (string)json_encode($e->body)];
    }
    return ['status' => 0, 'body' => 'no answer'];
};
$seed();
foreach ($bad as $name) {
    $r = $post(['90001' => $name, '90003' => 'two']);
    $t->check(
        'the settings page refuses ' . json_encode($name) . ": {$r['status']} {$r['body']}",
        400 === $r['status']
            && false !== strpos($r['body'], 'SCHEDULERLOGFILENAME must be a plain file name')
            && 'fogscheduler.log' === $value(90001) && 'one' === $value(90003)
    );
}
$r = $post(['90001' => 'mine.log', '90002' => '../stored.log', '90003' => 'two']);
$t->check(
    "it stores a plain name, and a stored bad name does not block the save: {$r['status']} {$r['body']}",
    202 === $r['status'] && 'mine.log' === $value(90001) && '../stored.log' === $value(90002)
        && 'two' === $value(90003)
);

// ---- The API description -------------------------------------------------------
$doc = json_encode(OpenAPI::document());
$t->check('the API description states the rule', false !== strpos((string)$doc, 'LOGFILENAME must be a plain file name'));

$t->finish();
