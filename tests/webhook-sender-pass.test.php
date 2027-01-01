<?php
/**
 * The webhook sender's pass: fan-out, drain, retries, pause, and what is
 * never stored or logged.
 *
 * ADR 0051 section 6. Runs WebhookSender::fanOut() and drain() on a real
 * server with the real webhook tables, with the HTTP send replaced by a
 * recording fake (the real send is in tests/webhook-sender.test.php) and the
 * owner policy replaced by a table (the policy's own wiring is pinned there).
 * It checks:
 *
 *   - fan-out: one delivery row per matching endpoint (event list, prefix,
 *     empty list), none for a disabled endpoint, a paused endpoint still
 *     gets a row, a restricted owner gets in-scope host events only, a
 *     hostless event goes only to an unrestricted owner, an owner without
 *     webhook.view gets none, a webhook.test event is never fanned out, a
 *     second fan-out adds no row
 *   - drain: sends only due, pending deliveries of enabled, unpaused
 *     endpoints, with the four X-FOG headers and a signature that verifies
 *     against the stored payload bytes; marks delivered; resets the dead count
 *   - the dual signature during a rotation and the single one after
 *   - the body version: a v1 endpoint gets the stored bytes and a v2 one the
 *     v2 body of the same event, also on a retry after a change of version,
 *     a redelivery and a test send
 *   - failure: a non-2xx answer keeps the first 1 KiB, a 2xx keeps none,
 *     retries are scheduled at 30 s, 2 min, 10 min, 1 h and 6 h (10 percent),
 *     the 6th failed attempt is dead, 50 dead deliveries pause the endpoint
 *   - a guard refusal is a failed attempt with the reason and nothing sent
 *   - no key file: the delivery stays pending and no attempt is counted, and
 *     the log names the endpoint once
 *   - the secret is in no body, no attempt row and no log line
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_webhook_pass_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/webhook-sender-pass.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP webhook sender pass: FOG_TEST_DSN not set\n";
    exit(0);
}

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = sys_get_temp_dir() . '/fog-wh-pass-' . getmypid();
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/webhook.key';
mkdir($keyDir, 0700, true);
$logFile = $keyRoot . '/sender.log';
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot, $logFile) {
    @unlink($keyFile);
    @unlink($logFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Service\WebhookSender;
use FOG\Webhook\Matcher;
use FOG\Webhook\SecretBox;
use FOG\Webhook\UrlGuard;

FogTestHarness::boot('webhook-sender-pass');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

$db = 'fog_webhook_pass_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = false === $user ? 'root' : $user;
$pass = false === $pass ? '' : $pass;
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    try {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot drop ' . $db . ': ' . $e->getMessage() . "\n");
    }
});
$pdo = new \PDO(
    directoryTestDsn($db),
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$reader = new \PDO(
    directoryTestDsn($db),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
$pdo->exec("SET SESSION sql_mode=''");
directoryTestBindPdodb($pdo);

$t = new FogChecks();

$key = bin2hex(random_bytes(32));
file_put_contents($keyFile, $key);
WebhookSender::$log = $logFile;

// The guard: public names resolve, nothing is "this server".
UrlGuard::$settings = [
    'FOG_WEBHOOK_ALLOW_SELF' => '0',
    'FOG_WEBHOOK_ALLOW_PRIVATE' => '1',
    'FOG_WEB_HOST' => ''
];
UrlGuard::$resolver = static function ($host) {
    return 'ok.example' === $host ? ['93.184.216.34'] : [];
};
UrlGuard::$interfaces = static function () {
    return [];
};
// No .fognetwork: the installed one on a dev box must not change a verdict.
UrlGuard::$networkFile = '/nonexistent/.fognetwork';

// Owners: 1 holds '*', 2 sees host 7 only, 3 has no webhook.view.
Matcher::$policy = [
    'exists' => static function ($o) {
        return $o >= 1 && $o <= 3;
    },
    'can' => static function ($perm, $o) {
        return 'webhook.view' === $perm && in_array($o, [1, 2], true);
    },
    'inScope' => static function ($h, $o) {
        return 1 === $o || (2 === $o && 7 === $h);
    },
    'unrestricted' => static function ($o) {
        return 1 === $o;
    },
    'unscoped' => static function ($o) {
        return false;
    }
];

/**
 * The fake HTTP send: records each call and answers what $answer says. An
 * object, not a closure over locals, because phpstan cannot see a by-ref
 * write from inside a closure and narrows the local to its first value.
 */
class FakeSend
{
    /** @var array */
    public $calls = [];

    /** @var array */
    public $answer = ['status' => 204, 'durationMs' => 3, 'body' => '', 'error' => ''];

    public function __invoke($url, $body, $headers, $address)
    {
        $this->calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers, 'address' => $address];
        return $this->answer;
    }

    public function forget()
    {
        $this->calls = [];
    }
}
$rec = new FakeSend();
WebhookSender::$send = $rec;

$secretA = 'whsec_' . bin2hex(random_bytes(12));
$secretB = 'whsec_' . bin2hex(random_bytes(12));
$secretPrev = 'whsec_' . bin2hex(random_bytes(12));
$all = [$secretA, $secretB, $secretPrev];

$endpoint = function ($id, $owner, $events, $enabled = 1, $paused = 0, $secret = null, $url = 'https://ok.example/hook') use ($pdo, $secretA) {
    $st = $pdo->prepare(
        'INSERT INTO webhookEndpoints (wepID, wepOwnerID, wepName, wepURL, wepEvents,'
        . ' wepEnabled, wepPaused, wepSecretHash, wepSecretEnc)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $secret = null === $secret ? $secretA : $secret;
    $st->execute([
        $id, $owner, "ep$id", $url, json_encode($events), $enabled, $paused,
        SecretBox::hash($secret), SecretBox::encrypt($secret)
    ]);
};
$event = function ($id, $wire, $hostID) use ($pdo) {
    $uuid = sprintf('00000000-0000-4000-8000-%012d', $id);
    $payload = json_encode([
        'id' => $uuid,
        'type' => $wire,
        'occurredAt' => '2026-12-12T16:20:30Z',
        'data' => ['taskID' => $id, 'hostID' => $hostID, 'taskTypeID' => 1, 'stateID' => 4]
    ], JSON_UNESCAPED_SLASHES);
    $pdo->prepare(
        'INSERT INTO webhookEvents (wevID, wevUuid, wevTaskID, wevWireName, wevPayload, wevOccurredAt, wevFannedOut)'
        . " VALUES (?, ?, ?, ?, ?, '2026-12-12 10:20:30', 0)"
    )->execute([$id, $uuid, $id, $wire, $payload]);
    return $uuid;
};
$scalar = function ($sql) use ($reader) {
    return $reader->query($sql)->fetchColumn();
};
$pairs = function () use ($reader) {
    $rows = $reader->query(
        'SELECT wdlEventID, wdlEndpointID FROM webhookDeliveries ORDER BY 1, 2'
    )->fetchAll(\PDO::FETCH_NUM);
    return array_map(static function ($r) {
        return $r[0] . ':' . $r[1];
    }, $rows);
};
$logText = function () use ($logFile) {
    return is_file($logFile) ? (string)file_get_contents($logFile) : '';
};

// ------------------------------------------------------------- fan-out

$endpoint(1, 1, []);                       // all events
$endpoint(2, 2, ['task.*']);               // prefix, restricted owner
$endpoint(3, 3, []);                       // no webhook.view
$endpoint(4, 1, ['task.failed']);          // one event
$endpoint(5, 1, [], 0);                    // disabled
$endpoint(6, 1, [], 1, 1);                 // paused
$endpoint(7, 9, []);                       // owner is gone
$e1 = $event(1, 'task.completed', 7);
$e2 = $event(2, 'task.failed', 8);
$e3 = $event(3, 'task.canceled', null);
$event(4, 'webhook.test', 7);

$n = WebhookSender::fanOut();
$t->check('fanOut() reports the three events it handled', 3 === $n);
$t->check(
    'each event goes to its matching endpoints and no other',
    [
        // e1: all-events, prefix owner-2 (host 7 in scope), the paused one
        '1:1', '1:2', '1:6',
        // e2: all-events, task.failed only, paused; owner 2 cannot see host 8
        '2:1', '2:4', '2:6',
        // e3 is hostless: only the unrestricted owner's endpoints
        '3:1', '3:6'
    ] === $pairs()
);
$t->check('a disabled endpoint gets no row', 0 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = 5'));
$t->check('an owner without webhook.view gets no row', 0 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = 3'));
$t->check('an owner that no longer exists gets no row', 0 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = 7'));
$t->check('a paused endpoint still gets rows, pending', 3 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = 6 AND wdlState = 'pending'"));
$t->check('the three events are marked fanned out', 3 === (int)$scalar('SELECT COUNT(*) FROM webhookEvents WHERE wevFannedOut = 1'));
$t->check('a webhook.test event is not fanned out and not marked', 0 === (int)$scalar('SELECT wevFannedOut FROM webhookEvents WHERE wevID = 4'));
$t->check('a second fanOut() has nothing to do', 0 === WebhookSender::fanOut() && 8 === count($pairs()));
// A crash after the rows and before the mark: the rows exist, the mark does
// not. The next pass must add no row.
$pdo->exec('UPDATE webhookEvents SET wevFannedOut = 0 WHERE wevID = 1');
WebhookSender::fanOut();
$t->check('re-fanning an event adds no duplicate row (INSERT IGNORE)', 8 === count($pairs()));

// --------------------------------------------------------------- drain

$rec->forget();
$sent = WebhookSender::drain();
$t->check('drain() attempts the 5 due deliveries of enabled, unpaused endpoints', 5 === $sent && 5 === count($rec->calls));
$t->check('and none for the paused endpoint: its rows stay pending with no attempt', 3 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = 6 AND wdlState = 'pending' AND wdlAttempts = 0"));
$t->check('the five are delivered', 5 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlState = 'delivered' AND wdlAttempts = 1"));
$t->check('the next time of a delivered row is NULL', null !== $scalar("SELECT wdlID FROM webhookDeliveries WHERE wdlState = 'delivered' LIMIT 1") && 0 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlState = 'delivered' AND wdlNextAttempt IS NOT NULL"));
$first = $rec->calls[0];
$h = [];
foreach ($first['headers'] as $line) {
    list($k, $v) = explode(': ', $line, 2);
    $h[$k] = $v;
}
$stored = (string)$scalar('SELECT wevPayload FROM webhookEvents WHERE wevID = 1');
$t->check('the body is the stored payload bytes', $stored === $first['body']);
$t->check('Content-Type is application/json', 'application/json' === ($h['Content-Type'] ?? ''));
$t->check('X-FOG-Event is the wire name', 'task.completed' === ($h['X-FOG-Event'] ?? ''));
$t->check('X-FOG-Delivery is the event id', $e1 === ($h['X-FOG-Delivery'] ?? ''));
$t->check('X-FOG-Timestamp is now, in Unix seconds', abs(time() - (int)($h['X-FOG-Timestamp'] ?? 0)) < 5);
$t->check(
    'X-FOG-Signature verifies against the stored bytes with the secret',
    'v1=' . hash_hmac('sha256', ($h['X-FOG-Timestamp'] ?? '') . '.' . $e1 . '.' . $stored, $secretA) === ($h['X-FOG-Signature'] ?? '')
);
$t->check('the connection address is the first checked address', '93.184.216.34' === $first['address']);
$t->check('a 2xx stores no response body and status 204', 5 === (int)$scalar('SELECT COUNT(*) FROM webhookAttempts WHERE watResponse IS NULL AND watStatus = 204'));
$t->check('and a second drain() has nothing due', 0 === WebhookSender::drain());

// ---------------------------------------------- the dual signature

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(10, 1, []);
$pdo->prepare(
    'UPDATE webhookEndpoints SET wepSecretHash = ?, wepSecretEnc = ?, wepPrevSecretEnc = ?, wepPrevSecretExpires = ? WHERE wepID = 10'
)->execute([
    SecretBox::hash($secretB), SecretBox::encrypt($secretB), SecretBox::encrypt($secretPrev),
    // The sender reads its clock through niceDate(), so the test does too.
    \FOG\Base\FOGBase::niceDate()->modify('+1 hour')->format('Y-m-d H:i:s')
]);
$ev = $event(20, 'task.completed', 7);
WebhookSender::fanOut();
$rec->forget();
WebhookSender::drain();
$sigLine = '';
foreach ($rec->calls[0]['headers'] as $line) {
    if (0 === strpos($line, 'X-FOG-Signature: ')) {
        $sigLine = substr($line, 17);
    }
}
$ts = '';
foreach ($rec->calls[0]['headers'] as $line) {
    if (0 === strpos($line, 'X-FOG-Timestamp: ')) {
        $ts = substr($line, 17);
    }
}
$payload20 = (string)$scalar('SELECT wevPayload FROM webhookEvents WHERE wevID = 20');
$sigFor = function ($secret) use ($ts, $ev, $payload20) {
    return 'v1=' . hash_hmac('sha256', $ts . '.' . $ev . '.' . $payload20, $secret);
};
$t->check('inside the rotation window the header holds the new, then the old signature', $sigFor($secretB) . ',' . $sigFor($secretPrev) === $sigLine);

$pdo->exec("UPDATE webhookEndpoints SET wepPrevSecretExpires = '2020-01-01 00:00:00' WHERE wepID = 10");
$event(21, 'task.completed', 7);
WebhookSender::fanOut();
$rec->forget();
WebhookSender::drain();
$sigLine = '';
$ts = '';
foreach ($rec->calls[0]['headers'] as $line) {
    if (0 === strpos($line, 'X-FOG-Signature: ')) {
        $sigLine = substr($line, 17);
    }
    if (0 === strpos($line, 'X-FOG-Timestamp: ')) {
        $ts = substr($line, 17);
    }
}
$payload21 = (string)$scalar('SELECT wevPayload FROM webhookEvents WHERE wevID = 21');
$t->check(
    'after the old secret expires the header holds one signature',
    'v1=' . hash_hmac('sha256', $ts . '.00000000-0000-4000-8000-000000000021.' . $payload21, $secretB) === $sigLine
);

// --------------------------------------------- failure, retries and dead

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(11, 1, []);
$event(30, 'task.failed', 7);
WebhookSender::fanOut();
$rec->answer = ['status' => 500, 'durationMs' => 12, 'body' => str_repeat('N', 3000), 'error' => ''];
$expected = [30, 120, 600, 3600, 21600];
$delayOk = true;
$states = [];
for ($attempt = 1; $attempt <= 6; $attempt++) {
    $pdo->exec("UPDATE webhookDeliveries SET wdlNextAttempt = '2000-01-01 00:00:00' WHERE wdlState = 'pending'");
    WebhookSender::drain();
    $row = $reader->query('SELECT wdlState, wdlAttempts, wdlNextAttempt FROM webhookDeliveries')->fetch(\PDO::FETCH_ASSOC);
    $states[] = $row['wdlState'] . '/' . $row['wdlAttempts'];
    if ($attempt <= 5) {
        $at = $reader->query('SELECT watTime FROM webhookAttempts ORDER BY watID DESC LIMIT 1')->fetchColumn();
        $gap = strtotime($row['wdlNextAttempt']) - strtotime((string)$at);
        $base = $expected[$attempt - 1];
        $delayOk = $delayOk && $gap >= (int)round($base * 0.9) - 1 && $gap <= (int)round($base * 1.1) + 1;
    }
}
$t->check('five failures stay pending, the sixth is dead', ['pending/1', 'pending/2', 'pending/3', 'pending/4', 'pending/5', 'dead/6'] === $states);
$t->check('each retry is scheduled at 30 s, 2 min, 10 min, 1 h, 6 h within 10 percent', $delayOk);
$t->check('a dead row has no next time', null === $reader->query('SELECT wdlNextAttempt FROM webhookDeliveries')->fetchColumn());
$t->check('six attempt rows exist', 6 === (int)$scalar('SELECT COUNT(*) FROM webhookAttempts'));
$t->check('a non-2xx answer keeps exactly its first 1 KiB', 6 === (int)$scalar('SELECT COUNT(*) FROM webhookAttempts WHERE LENGTH(watResponse) = 1024 AND watStatus = 500'));
$t->check('one dead delivery counts once on the endpoint', 1 === (int)$scalar('SELECT wepDeadCount FROM webhookEndpoints WHERE wepID = 11'));
$t->check('and does not pause it', 0 === (int)$scalar('SELECT wepPaused FROM webhookEndpoints WHERE wepID = 11'));
$rec->forget();
$t->check('a dead delivery is never sent again', 0 === WebhookSender::drain() && 0 === count($rec->calls));

// Pause at 50: the 50th dead delivery.
$pdo->exec('UPDATE webhookEndpoints SET wepDeadCount = 49 WHERE wepID = 11');
$event(31, 'task.failed', 7);
WebhookSender::fanOut();
$pdo->exec("UPDATE webhookDeliveries SET wdlAttempts = 5 WHERE wdlEventID = 31");
$pdo->exec("UPDATE webhookDeliveries SET wdlNextAttempt = '2000-01-01 00:00:00' WHERE wdlEventID = 31");
WebhookSender::drain();
$t->check('the 50th dead delivery pauses the endpoint', 50 === (int)$scalar('SELECT wepDeadCount FROM webhookEndpoints WHERE wepID = 11') && 1 === (int)$scalar('SELECT wepPaused FROM webhookEndpoints WHERE wepID = 11'));
$t->check('and the log says so', false !== strpos($logText(), 'paused'));
$event(32, 'task.failed', 7);
WebhookSender::fanOut();
$rec->forget();
WebhookSender::drain();
$t->check('a paused endpoint gets a pending row and no send', 0 === count($rec->calls) && 1 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEventID = 32 AND wdlState = 'pending' AND wdlAttempts = 0"));

// A delivered one resets the count.
$pdo->exec('UPDATE webhookEndpoints SET wepPaused = 0, wepDeadCount = 7 WHERE wepID = 11');
$rec->answer = ['status' => 200, 'durationMs' => 5, 'body' => 'fine', 'error' => ''];
$pdo->exec("UPDATE webhookDeliveries SET wdlNextAttempt = '2000-01-01 00:00:00' WHERE wdlState = 'pending'");
WebhookSender::drain();
$t->check('a delivered delivery resets the dead count to 0', 0 === (int)$scalar('SELECT wepDeadCount FROM webhookEndpoints WHERE wepID = 11'));
$t->check('and a 200 answer stores no body', 0 === (int)$scalar("SELECT COUNT(*) FROM webhookAttempts WHERE watStatus = 200 AND watResponse IS NOT NULL"));

// --------------------------------------------------- a guard refusal

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(12, 1, [], 1, 0, null, 'http://127.0.0.1:9/hook');
$event(40, 'task.completed', 7);
WebhookSender::fanOut();
$rec->forget();
WebhookSender::drain();
$t->check('a URL the guard refuses is not sent', 0 === count($rec->calls));
$t->check(
    'it is a failed attempt with status 0 and the reason',
    1 === (int)$scalar("SELECT COUNT(*) FROM webhookAttempts WHERE watStatus = 0 AND watError LIKE '%loopback%'")
    && 'pending' === $scalar('SELECT wdlState FROM webhookDeliveries') && 1 === (int)$scalar('SELECT wdlAttempts FROM webhookDeliveries')
);

// ---- the guard's own-address set is rebuilt by every pass (resetCache)
// Pass 1: ok.example is not this server, and ghost.example (a self name) does
// not resolve. Between the passes .fognetwork gains the address ok.example
// resolves to, as the installer would publish it. Only the start of pass 2
// can drop the set that pass 1 cached, so a runPass() with no resetCache()
// sends in pass 2 and the test fails.

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$netFile = $keyRoot . '/fognetwork';
file_put_contents($netFile, "NET_extra_server_names='ghost.example'\n");
UrlGuard::$networkFile = $netFile;
UrlGuard::resetCache();
$endpoint(14, 1, []);
$event(90, 'task.completed', 7);
$rec->forget();
$rec->answer = ['status' => 204, 'durationMs' => 1, 'body' => '', 'error' => ''];
@unlink($logFile);
WebhookSender::runPass();
$t->check('guard pass 1: the URL is not this server, so it is sent', 1 === count($rec->calls));
$t->check('guard pass 1: the unresolved self name is logged once', 1 === substr_count($logText(), 'ghost.example'));
file_put_contents($netFile, "NET_extra_server_names='ghost.example'\nNET_extra_server_ips='93.184.216.34'\n");
$event(91, 'task.completed', 7);
$rec->forget();
@unlink($logFile);
WebhookSender::runPass();
$t->check('guard pass 2: the address is now this server, so nothing is sent', 0 === count($rec->calls));
$t->check('guard pass 2: the attempt is a refusal naming this server', 1 === (int)$scalar("SELECT COUNT(*) FROM webhookAttempts WHERE watStatus = 0 AND watError LIKE '%this server%'"));
$t->check('guard pass 2: the unresolved self name is logged once again', 1 === substr_count($logText(), 'ghost.example'));
UrlGuard::$networkFile = '/nonexistent/.fognetwork';
UrlGuard::resetCache();
unlink($netFile);

// ----------------------- S1: a pass drops the permission caches

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
// Real roles for owner 1, read by the real Authorization::can(). Only the
// owner policy's webhook.view check is real here; the rest is the table.
$fakePolicy = Matcher::$policy;
Matcher::$policy = [
    'exists' => $fakePolicy['exists'],
    'can' => static function ($perm, $o) {
        return \FOG\Auth\Authorization::can($perm, $o);
    },
    'inScope' => static function ($h, $o) {
        return true;
    },
    'unrestricted' => static function ($o) {
        return true;
    },
    'unscoped' => static function ($o) {
        return true;
    }
];
$pdo->exec("INSERT INTO roleUserAssoc (ruaName, ruaRoleID, ruaUserID) VALUES ('r', 1, 1)");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (1, '*')");
$endpoint(20, 1, []);
$event(60, 'task.completed', 7);
WebhookSender::runPass();
$t->check('pass 1: the owner holds webhook.view, so the event is fanned out', 1 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEventID = 60'));
// The owner loses the permission between two passes. The cache that pass 1
// filled still says '*'; only the start of pass 2 can drop it.
$pdo->exec('DELETE FROM rolePermissions');
$event(61, 'task.completed', 7);
WebhookSender::runPass();
$t->check('pass 2: the owner lost webhook.view, so the second event gets no row', 0 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEventID = 61'));
$t->check('and the event is still marked fanned out', 1 === (int)$scalar('SELECT wevFannedOut FROM webhookEvents WHERE wevID = 61'));
$siteCache = new \ReflectionProperty(\FOG\Auth\SiteScope::class, '_userSites');
$siteCache->setAccessible(true);
$siteCache->setValue(null, [1 => ['stale']]);
WebhookSender::runPass();
$t->check('a pass also drops the site scope cache', [] === $siteCache->getValue());
Matcher::$policy = $fakePolicy;
$pdo->exec('DELETE FROM roleUserAssoc');

// --------------------- S4: a pause stops the rest of the same pass

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(21, 1, []);
foreach ([70, 71, 72] as $id) {
    $event($id, 'task.completed', 7);
}
WebhookSender::fanOut();
// The next failure is the 6th attempt (dead) and the 50th dead delivery.
$pdo->exec('UPDATE webhookDeliveries SET wdlAttempts = 5');
$pdo->exec('UPDATE webhookEndpoints SET wepDeadCount = 49 WHERE wepID = 21');
$rec->forget();
$rec->answer = ['status' => 500, 'durationMs' => 2, 'body' => 'no', 'error' => ''];
WebhookSender::drain();
$t->check('the endpoint is paused by the first dead delivery', 1 === (int)$scalar('SELECT wepPaused FROM webhookEndpoints WHERE wepID = 21'));
$t->check('and only that one delivery was sent in the pass', 1 === count($rec->calls));
$t->check('the other two stay pending with no new attempt', 2 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlState = 'pending' AND wdlAttempts = 5") && 1 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlState = 'dead'"));

// ----------- S5: the owner is checked again at send time (fail closed)

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(22, 1, []);
$endpoint(23, 2, []);
$event(80, 'task.completed', 7);
$event(81, 'task.completed', null);
WebhookSender::fanOut();
$queued = (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries');
// A webhook.test delivery, as Endpoints::testSend() writes it.
$event(82, 'webhook.test', null);
$pdo->exec("INSERT INTO webhookDeliveries (wdlEventID, wdlEndpointID, wdlState, wdlAttempts, wdlNextAttempt) VALUES (82, 22, 'pending', 0, '2000-01-01 00:00:00')");
$pdo->exec("INSERT INTO webhookDeliveries (wdlEventID, wdlEndpointID, wdlState, wdlAttempts, wdlNextAttempt) VALUES (82, 23, 'pending', 0, '2000-01-01 00:00:00')");
$pdo->exec("UPDATE webhookDeliveries SET wdlNextAttempt = '2000-01-01 00:00:00'");
$t->check('S5 fixture: the fan-out queued 3 (owner 1: 80, 81; owner 2: 80), then 2 test deliveries', 3 === $queued && 5 === (int)$scalar('SELECT COUNT(*) FROM webhookDeliveries'));
// Owner 1 loses webhook.view after the fan-out. Owner 2 keeps it.
$view = [1 => false, 2 => true];
$stored = Matcher::$policy;
Matcher::$policy['can'] = static function ($perm, $o) use (&$view) {
    return 'webhook.view' === $perm && !empty($view[$o]);
};
$rec->forget();
$rec->answer = ['status' => 204, 'durationMs' => 1, 'body' => '', 'error' => ''];
WebhookSender::drain();
$deadFor = function ($ep) use ($scalar) {
    return (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlEndpointID = $ep AND wdlState = 'dead'");
};
$t->check('owner 1 lost webhook.view: its 3 deliveries are dead', 3 === $deadFor(22));
$t->check('and the attempt row says why, status 0', 3 === (int)$scalar("SELECT COUNT(*) FROM webhookAttempts WHERE watStatus = 0 AND watError = 'owner may no longer receive this event'"));
$t->check('and that does not count toward the pause', 0 === (int)$scalar('SELECT wepDeadCount FROM webhookEndpoints WHERE wepID = 22') && 0 === (int)$scalar('SELECT wepPaused FROM webhookEndpoints WHERE wepID = 22'));
$t->check('owner 2 (restricted) still gets the host 7 event', 'delivered' === $scalar('SELECT wdlState FROM webhookDeliveries WHERE wdlEventID = 80 AND wdlEndpointID = 23'));
$t->check('the webhook.test delivery of the owner who lost view is dead', 'dead' === $scalar('SELECT wdlState FROM webhookDeliveries WHERE wdlEventID = 82 AND wdlEndpointID = 22'));
$t->check('the webhook.test delivery of an owner who holds view is sent (hostless, no scope rule)', 'delivered' === $scalar('SELECT wdlState FROM webhookDeliveries WHERE wdlEventID = 82 AND wdlEndpointID = 23'));
$t->check('only the two deliveries of owner 2 were sent', 2 === count($rec->calls));
$pdo->exec('DELETE FROM webhookAttempts');
Matcher::$policy = $stored;

// ---------------------------------- the body version of each endpoint

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(30, 1, []);
$endpoint(31, 1, []);
$version = static function ($id, $value) use ($pdo) {
    $pdo->exec("UPDATE webhookEndpoints SET wepApiVersion = '$value' WHERE wepID = $id");
};
$version(31, 'v2');
// The headers of a call, and whether the signature is of the bytes sent.
$headersOf = static function (array $call) {
    $h = [];
    foreach ($call['headers'] as $line) {
        list($k, $v) = explode(': ', $line, 2);
        $h[$k] = $v;
    }
    return $h;
};
$signed = static function (array $call) use ($headersOf, $secretA) {
    $h = $headersOf($call);
    return 'v1=' . hash_hmac(
        'sha256',
        $h['X-FOG-Timestamp'] . '.' . $h['X-FOG-Delivery'] . '.' . $call['body'],
        $secretA
    ) === $h['X-FOG-Signature'];
};
$uuid90 = $event(90, 'task.failed', 7);
$stored90 = (string)$scalar('SELECT wevPayload FROM webhookEvents WHERE wevID = 90');
$body90 = '{"id":"' . $uuid90 . '","type":"task.failed","apiVersion":"v2","occurredAt":"2026-12-12T16:20:30Z",'
    . '"data":{"taskId":90,"hostId":7,"typeId":1,"stateId":4}}';
WebhookSender::fanOut();
$rec->forget();
$rec->answer = ['status' => 500, 'durationMs' => 1, 'body' => '', 'error' => ''];
WebhookSender::drain();
$t->check('one event goes to both endpoints', 2 === count($rec->calls));
list($toV1, $toV2) = $rec->calls;
$t->check('the v1 endpoint gets the stored bytes', $stored90 === $toV1['body']);
$t->check('the v2 endpoint gets the v2 body: ' . $toV2['body'], $body90 === $toV2['body']);
$t->check('each signature is of the bytes sent', $signed($toV1) && $signed($toV2));
$t->check(
    'both have the same event id and event name',
    $uuid90 === $headersOf($toV1)['X-FOG-Delivery'] && $uuid90 === $headersOf($toV2)['X-FOG-Delivery']
    && 'task.failed' === $headersOf($toV1)['X-FOG-Event'] && 'task.failed' === $headersOf($toV2)['X-FOG-Event']
);
$t->check('the stored payload did not change', $stored90 === $scalar('SELECT wevPayload FROM webhookEvents WHERE wevID = 90'));
// The two swap between the first attempt and the retry.
$version(30, 'v2');
$version(31, 'v1');
$pdo->exec("UPDATE webhookDeliveries SET wdlNextAttempt = '2020-01-01 00:00:00'");
$rec->forget();
$rec->answer = ['status' => 204, 'durationMs' => 1, 'body' => '', 'error' => ''];
WebhookSender::drain();
$t->check(
    'a retry has the version the endpoint has then, and the same event id',
    [$body90, $stored90] === array_column($rec->calls, 'body')
    && $signed($rec->calls[0]) && $signed($rec->calls[1])
    && $uuid90 === $headersOf($rec->calls[0])['X-FOG-Delivery']
);
// A redelivery and a test send, through the service.
FogTestHarness::setStatic('FOGBase', 'FOGUser', (new \FOG\Items\User())->set('id', 1)->set('name', 'probe'));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['webhook.view', 'webhook.edit']]);
\FOG\Webhook\Endpoints::redeliver((int)$scalar('SELECT wdlID FROM webhookDeliveries WHERE wdlEndpointID = 30'));
$rec->forget();
WebhookSender::drain();
$t->check('a redelivery of a v1 delivery to an endpoint that is v2 now has the v2 body', [$body90] === array_column($rec->calls, 'body'));
foreach ([30 => '{"webhookId":30}', 31 => '{"endpoint":31}'] as $id => $data) {
    \FOG\Webhook\Endpoints::testSend($id);
    $rec->forget();
    WebhookSender::drain();
    $sent = (string)($rec->calls[0]['body'] ?? '');
    $t->check(
        "a test send to endpoint $id has data $data: $sent",
        1 === count($rec->calls) && $data === json_encode(json_decode($sent, true)['data'] ?? null) && $signed($rec->calls[0])
    );
}
// The names in `fields` come from the v2 field table, here in the daemon.
$pdo->prepare(
    "INSERT INTO webhookEvents (wevID, wevUuid, wevWireName, wevPayload) VALUES (95, 'e-95', 'image.updated', ?)"
)->execute(['{"id":"e-95","type":"image.updated","occurredAt":"2026-12-12T16:20:30Z","data":{"imageID":4,"fields":["isEnabled","osID"]}}']);
$version(30, 'v2');
$yes = static function () {
    return true;
};
Matcher::$policy = ['can' => $yes, 'unrestricted' => $yes] + $fakePolicy;
WebhookSender::fanOut();
$rec->forget();
WebhookSender::drain();
Matcher::$policy = $fakePolicy;
$t->check(
    'an image.updated has the v2 names: ' . json_encode(array_column($rec->calls, 'body')),
    2 === count($rec->calls)
    && '{"id":"e-95","type":"image.updated","apiVersion":"v2","occurredAt":"2026-12-12T16:20:30Z",'
    . '"data":{"imageId":4,"fields":["isEnabled","osId"]}}' === $rec->calls[0]['body']
);
$pdo->exec('DELETE FROM webhookAttempts');

// ------------------------------------------------------ no key file

$pdo->exec('DELETE FROM webhookDeliveries');
$pdo->exec('DELETE FROM webhookEvents');
$pdo->exec('DELETE FROM webhookEndpoints');
$pdo->exec('DELETE FROM webhookAttempts');
$endpoint(13, 1, []);
$event(50, 'task.completed', 7);
$event(51, 'task.failed', 7);
WebhookSender::fanOut();
unlink($keyFile);
@unlink($logFile);
$rec->forget();
$rec->answer = ['status' => 204, 'durationMs' => 1, 'body' => '', 'error' => ''];
$n = WebhookSender::drain();
$t->check('with no key file nothing is sent and no attempt is counted', 0 === $n && 0 === count($rec->calls) && 0 === (int)$scalar('SELECT COUNT(*) FROM webhookAttempts') && 2 === (int)$scalar("SELECT COUNT(*) FROM webhookDeliveries WHERE wdlState = 'pending' AND wdlAttempts = 0"));
$t->check('and the log names the endpoint once for the two deliveries', 1 === substr_count($logText(), 'endpoint 13'));
file_put_contents($keyFile, $key);
WebhookSender::drain();
$t->check('with the key back the deliveries go out', 2 === count($rec->calls));

// ----------------------------------------------- the secret is never kept

$bodies = $reader->query('SELECT wevPayload FROM webhookEvents')->fetchAll(\PDO::FETCH_COLUMN);
$attempts = $reader->query('SELECT CONCAT_WS("|", watStatus, IFNULL(watResponse, ""), watError) FROM webhookAttempts')->fetchAll(\PDO::FETCH_COLUMN);
$text = implode("\n", $bodies) . "\n" . implode("\n", $attempts) . "\n" . $logText();
foreach ($all as $i => $secret) {
    $t->check("secret $i is in no body, no attempt row and no log line", false === strpos($text, $secret));
}
$t->check('no signature value is in an attempt row or the log', false === strpos(implode("\n", $attempts) . $logText(), 'v1='));
$t->check('the log names the event and the delivery id, not a URL', false !== strpos($logText(), '00000000-0000-4000-8000-000000000050') && false === strpos($logText(), 'ok.example'));

$t->finish();
