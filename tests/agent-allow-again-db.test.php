<?php

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent allow again: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/agent-enroll-db.php';

use FOG\Agent\Enrollment;
use FOG\Agent\Seat;
use FOG\Base\FOGBase;
use FOG\Items\User;
use FOG\Router\ReadScope;
use FOG\Router\RouteAgent;
use FOG\Router\RouteRequest;
use FOG\Router\V2Handler;
use FOG\Router\V2Service;

if ('worker' === ($argv[1] ?? '')) {
    error_reporting(E_ALL & ~E_DEPRECATED);
    FogTestHarness::boot('allowagain-worker');
    $connection = efdConnect($argv[2]);
    efdBind($connection, $argv[2]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    echo "ready\n";
    try {
        $action = $argv[5];
        if ('approve' === $action) {
            Enrollment::approve((int)$argv[3], 'tester', null, null, null, $argv[4]);
        } elseif ('deny' === $action) {
            Enrollment::deny((int)$argv[3], 'tester', $argv[4]);
        } else {
            Enrollment::allowAgain((int)$argv[3], 'tester', $argv[4]);
        }
        echo "decision=200\n";
    } catch (\RuntimeException $error) {
        echo 'decision=' . $error->getCode() . "\n";
    }
    FogTestHarness::verdict(0);
}

$pdo = efdBoot('allowagain');
$t = new FogChecks();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$mac = '02:00:00:41:71:01';
$host = enrollMacHost($pdo, 'reopen-test', 0, [$mac]);
$pdo->exec("UPDATE hosts SET hostLastDeploy = NULL WHERE hostID = $host");
list($poll, $fingerprint) = enrollMacAgent('reopen-test', [$mac]);
$t->check('initial contact waits', strpos($poll(), '202 ') === 0);
$id = (int)$pdo->query('SELECT aeID FROM agentEnrollment')->fetchColumn();
$row = static function () use ($pdo, $id) {
    return $pdo->query("SELECT * FROM agentEnrollment WHERE aeID = $id")->fetch(\PDO::FETCH_ASSOC);
};
$version = static function () use ($row, $id) {
    return Enrollment::decisionVersion($id, $row()['aeDecisionVersion']);
};
$http = static function (callable $call) {
    try {
        $call();
        return 200;
    } catch (\RuntimeException $error) {
        return (int)$error->getCode();
    }
};

Enrollment::deny($id, 'tester');
$denied = $row();
$oldVersion = $version();
$list = iterator_to_array(RouteAgent::pendingEnrollments('denied'));
$t->check('denied list carries the version and no CSR or certificate', ($list[0][0]['decisionVersion'] ?? null) === $oldVersion
    && !array_intersect(['csr', 'cert'], array_keys($list[0][0])));
$v2List = static function (string $query) {
    FogTestHarness::setStatic('FOGBase', 'requesturi', '/api/v2/agent-enrollments' . $query);
    list($status, $stream) = V2Handler::handle(
        ReadScope::forRoute('list', 'agentenrollment'),
        ['op' => 'list', 'class' => 'agentenrollment', 'method' => 'GET'],
        0
    );
    rewind($stream);
    $body = json_decode((string)stream_get_contents($stream), true);
    fclose($stream);
    return [$status, $body['data'] ?? []];
};
list($status, $v2Rows) = $v2List('?filter%5Bstate%5D=denied');
$t->check('the v2 list filters and returns the same denied decision version', $status === 200
    && ($v2Rows[0]['decisionVersion'] ?? null) === $oldVersion && ($v2Rows[0]['state'] ?? null) === 'denied');
$t->check('the v2 list defaults to Pending', $v2List('') === [200, []]);
$t->check('still denied on repeat contact', strpos($poll(), '403 ') === 0);

$pdo->exec("CREATE TRIGGER refuse_reopen_audit BEFORE INSERT ON auditLog FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture audit refused'");
$t->check('audit failure refuses reopening', 500 === $http(static function () use ($id, $oldVersion) {
    Enrollment::allowAgain($id, 'tester', $oldVersion);
}));
$pdo->exec('DROP TRIGGER refuse_reopen_audit');
$t->check('audit failure rolls back the state and the version', $row()['aeState'] === 'denied' && $version() === $oldVersion);

RouteRequest::useBody((object)['decisionVersion' => $oldVersion]);
// As the router does for /api/v1.
\FOG\Router\Problem::setStrict(true);
$action = RouteAgent::agentEnrollmentDecide($id, 'allow-again');
$t->check('the v1 action returns the native decision response', $action['state'] === 'pending' && $action['id'] === $id);
$reopened = $row();
$t->check('reopening retains the identity and enters manual pending', $reopened['aeState'] === 'pending'
    && $reopened['aeDecidedVia'] === Enrollment::VIA_REOPENED
    && $reopened['aeCert'] === ''
    && !array_diff_assoc(
        array_intersect_key($denied, array_flip(['aeHostID', 'aeFingerprint', 'aeCSR', 'aeIdentity', 'aeReason'])),
        $reopened
    ));
$t->check('reopening writes a single decision audit', '1' === (string)$pdo->query(
    "SELECT COUNT(*) FROM auditLog WHERE alText LIKE 'enrollment % returned from denied to pending by field-tester'"
)->fetchColumn());

$pdo->prepare("INSERT INTO agentEnrollToken (atName, atHash, atUses, atExpires) VALUES ('reopen fixture', ?, 1, NOW() + INTERVAL 1 DAY)")
    ->execute([hash('sha256', 'fixture-token')]);
$t->check('a valid token does not approve or spend its use', strpos($poll(['token' => 'fixture-token']), '202 ') === 0
    && 1 === (int)$pdo->query('SELECT atUses FROM agentEnrollToken')->fetchColumn());

$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_AGENT_ENROLL_DEPLOY_WINDOW', '24')"
    . ' ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)');
FOGBase::setSetting('FOG_AGENT_ENROLL_DEPLOY_WINDOW', '24');
$pdo->prepare('UPDATE hosts SET hostLastDeploy = ? WHERE hostID = ?')
    ->execute([FOGBase::niceDate()->format('Y-m-d H:i:s'), $host]);
$t->check('a recent deploy does not approve a reopened row', Enrollment::recentDeploy(new \FOG\Items\Host($host))
    && strpos($poll(), '202 ') === 0 && $row()['aeState'] === 'pending');
$t->check('automatic paths leave the host without an Agent seat',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM hostAgents')->fetchColumn());

Enrollment::deny($id, 'tester');
$t->check('a delayed retry cannot reopen a newer denial', 409 === $http(static function () use ($id, $oldVersion) {
    V2Service::decide($id, 'allow-again', (object)['decisionVersion' => $oldVersion]);
}) && $row()['aeState'] === 'denied');
$t->check('the new denial still holds the original key', $row()['aeFingerprint'] === $fingerprint);

$pdo->prepare('UPDATE agentEnrollment SET aeCSR = ?, aeReason = ?, aeIdentity = ? WHERE aeID = ?')
    ->execute([Seat::MARKER_CSR, Enrollment::REASON_REMOVED, '{}', $id]);
$v2 = V2Service::decide($id, 'allow-again', (object)['decisionVersion' => $version()]);
$t->check('the v2 action returns the pending decision and host', $v2[0] === 200 && $v2[1]['state'] === 'pending'
    && $v2[1]['hostId'] === $host);
$t->check('the placeholder waits for a new CSR', 409 === $http(static function () use ($id) {
    Enrollment::approve($id, 'tester');
}) && $row()['aeCSR'] === Seat::MARKER_CSR);
$t->check('a poll adopts the CSR without losing the manual hold', strpos($poll(), '202 ') === 0
    && $row()['aeCSR'] !== Seat::MARKER_CSR && $row()['aeDecidedVia'] === Enrollment::VIA_REOPENED);

Enrollment::deny($id, 'tester');
$reviewed = $version();
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->beginTransaction();
$pdo->query("SELECT aeID FROM agentEnrollment WHERE aeID = $id FOR UPDATE")->closeCursor();
$children = [];
try {
    foreach (['allow-again', 'allow-again', 'approve', 'deny'] as $action) {
        $process = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . sys_get_temp_dir(), __FILE__, 'worker', $database, (string)$id, $reviewed, $action],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start a competing decision');
        }
        fclose($pipes[0]);
        $children[] = [$process, $pipes[1]];
        $t->check('competing ' . $action . ' started', "ready\n" === str_replace("\r", '', (string)fgets($pipes[1])));
    }
} finally {
    $pdo->rollBack();
}
$decisions = [];
foreach ($children as [$process, $output]) {
    $reply = (string)stream_get_contents($output);
    fclose($output);
    proc_close($process);
    preg_match('/decision=(\d+)/', $reply, $match);
    $decisions[] = (int)($match[1] ?? 0);
}
sort($decisions);
$t->check('competing decisions for the same denial commit once',
    $decisions === [200, 409, 409, 409] && $row()['aeState'] === 'pending');

Enrollment::deny($id, 'tester');
$pdo->exec('ALTER TABLE agentEnrollment DROP COLUMN aeDecisionVersion');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4171-enrollment-decision-version.php';
foreach ($step['run']() as $sql) {
    $pdo->exec($sql);
}
$legacyVersion = $version();
foreach ($step['run']() as $sql) {
    $pdo->exec($sql);
}
$t->check('the named upgrade keeps an existing denial and assigns one stable version',
    $row()['aeState'] === 'denied' && $version() === $legacyVersion && 1 === preg_match('/:[0-9a-f]{32}$/', $legacyVersion));

$t->finish();
