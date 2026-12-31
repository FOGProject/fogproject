<?php
/**
 * An admin selects the host of an agent request whose MACs tie between hosts,
 * on the Pending Agents page and over the API (#4510).
 *
 * THE RISK. The selected host gets the key of the agent. A host outside the
 * tie, or one of another site, must never get it, and the answer must not
 * tell the two apart. A failed read is no permission.
 *
 * The world is the one of lib/site-walk.php. Request 3 has no host. Hosts 1
 * and 3 are of the north, host 2 of the south. The signer is a `sudo` of this
 * test, which writes a certificate and runs nothing.
 *
 * Needs FOG_TEST_DSN and php-cgi. Skips without FOG_TEST_DSN.
 *
 * Usage: FOG_TEST_DSN=... php tests/select-tied-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\Enrollment;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP select tied host: FOG_TEST_DSN not set\n";
    exit(0);
}
if (getenv('SELECT_TIED_BASE')) {
    define('FOG_BASE_DIR', (string)getenv('SELECT_TIED_BASE'));
}

require_once __DIR__ . '/lib/site-walk.php';
siteWalkChild();

$pdo = efdBoot('selecttied');
$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-select-tied-' . bin2hex(random_bytes(8));
if (!mkdir($work . '/bin', 0700, true) || !mkdir($work . '/base/nodecert-staging', 0700, true)) {
    echo "FAIL: no work directory\n";
    exit(1);
}
register_shutdown_function(static function () use ($work) {
    // FOG makes its own directories in the base.
    foreach (
        new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $path
    ) {
        $path->isDir() ? rmdir((string)$path) : unlink((string)$path);
    }
    rmdir($work);
});
file_put_contents($work . '/bin/sudo', "#!/bin/sh\nprintf test-leaf > '$work/base/nodecert-staging/'\"\$4\".pem\n");
chmod($work . '/bin/sudo', 0700);
putenv('SELECT_TIED_BASE=' . $work . '/base');
putenv('PATH=' . $work . '/bin:' . getenv('PATH'));

$tied = ['macs' => ['02:00:00:00:00:a1', '02:00:00:00:00:a3']];
$crossSite = ['macs' => ['02:00:00:00:00:a1', '02:00:00:00:00:a2']];
/** The world again, with request 3 as an identity conflict with no host. */
$seed = static function (array $identity, array $more = []) use ($pdo) {
    siteWalkSeed($pdo);
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_HOST_IDENTIFY_SMBIOS'");
    $pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_HOST_IDENTIFY_SMBIOS', 'log')");
    $pdo->exec('DELETE FROM `hostMAC`');
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES "
        . "(1, '02:00:00:00:00:a1', 1), (2, '02:00:00:00:00:a2', 1), (3, '02:00:00:00:00:a3', 1)");
    $pdo->prepare("UPDATE `agentEnrollment` SET `aeIdentity` = ?, `aeReason` = 'identity-conflict', `aeHostname` = 'desk-7', `aeOS` = 'linux' WHERE `aeID` = 3")
        ->execute([json_encode($identity)]);
    foreach ($more as $sql) {
        $pdo->exec($sql);
    }
};
/** All that an approval writes. */
$stored = static function () use ($pdo) {
    $out = [];
    foreach (['agentEnrollment', 'hostAgents', 'hosts', 'hostMAC'] as $table) {
        $out[] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($out);
};
$row = static function () use ($pdo) {
    return implode(' ', (array)$pdo->query('SELECT `aeState`, IFNULL(`aeHostID`, 0) FROM `agentEnrollment` WHERE `aeID` = 3')->fetch(\PDO::FETCH_NUM));
};
/** Each way answers [status, the text of a refusal]. */
$ways = [
    'page' => static function ($user, $select, array $more = [], $id = 3) use ($pdo) {
        $lists = ['pending' => [$id], 'hosts' => [$id => 0]] + (null === $select ? [] : ['select' => [$id => $select]]);
        $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
            'kind' => 'page', 'class' => HostManagement::class, 'method' => 'pendingAgentsAjax',
            'post' => ['approvepending' => 1], 'lists' => $lists,
        ]);

        return [$got['status'], (string)(json_decode($got['body'], true)['error'] ?? $got['body'])];
    },
    'API' => static function ($user, $select, array $more = [], $id = 3) use ($pdo) {
        $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
            'kind' => 'route', 'cgi' => true, 'method' => 'agentEnrollmentDecide', 'args' => [$id, 'approve'],
            'body' => json_encode((object)(null === $select ? [] : ['hostID' => $select])),
        ]);

        return [$got['status'], (string)(json_decode($got['body'], true)['error'] ?? $got['body'])];
    },
];
$dialog = static function ($user = 1, array $more = []) use ($pdo) {
    $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
        'kind' => 'page', 'class' => HostManagement::class, 'method' => 'getPendingAgentHosts', 'get' => ['enrollment' => '3'],
    ]);
    $answer = (array)json_decode($got['body'], true);

    return ['status' => $got['status'], 'names' => array_column($answer['hosts'] ?? [], 'name', 'id')] + $answer + ['text' => '', 'selectable' => null, 'error' => ''];
};

$notOne = 'This host cannot be selected for the request.';
// What is stored before a refusal.
$before = $stored();
foreach ($ways as $way => $approve) {
    // A refusal of the page names the computer.
    $has = static function (array $got, $text) use ($way) {
        return false !== strpos($got[1], $text) && ('page' !== $way || false !== strpos($got[1], 'desk-7: '));
    };
    $refused = static function ($what, array $got, $text, $status) use ($t, $way, $has, $stored, &$before) {
        $t->check("$way, $what: refused, got " . json_encode($got), $has($got, $text) && ('page' === $way ? 400 : $status) === $got[0]);
        $t->check("$way, $what: nothing written", $before === $stored());
    };

    $seed($tied);
    $got = $approve(1, 1);
    $t->check("$way, a tied host: approved, got " . json_encode($got), $got[0] < 300 && 'issued 1' === $row());
    $t->check("$way, a tied host: it has the seat", 'f3' === $pdo->query("SELECT `haFingerprint` FROM `hostAgents` WHERE `haHostID` = 1 AND `haOS` = 'linux'")->fetchColumn());
    $audit = implode("\n", $pdo->query('SELECT `alText` FROM `auditLog`')->fetchAll(\PDO::FETCH_COLUMN));
    $t->check("$way, a tied host: the audit names it and the tie, got $audit", false !== strpos($audit, 'host 1 selected by admin, tied hosts: 1, 3'));

    $seed($tied);
    $before = $stored();
    $refused('no host selected', $approve(1, null), 'page' === $way ? 'No host is chosen yet.' : 'enrollment is not bound to a host', 409);
    $outside = $approve(1, 2);
    $refused('a host outside the tie', $outside, $notOne, 409);
    $refused('a host that does not exist', $approve(1, 4711), $notOne, 409);
    $refused('host 0', $approve(1, 0), $notOne, 409);
    // This read ends the whole request, on both ways.
    $got = $approve(1, 1, ['fail' => 'FROM `hostMAC`']);
    $t->check("$way, a failed read of the MACs: an error, got " . json_encode($got), 500 === $got[0] && $before === $stored());

    $seed($crossSite);
    $before = $stored();
    $hidden = $approve(2, 2);
    $refused('a tied host of another site', $hidden, $notOne, 409);
    $t->check("$way: a hidden host reads as one outside the tie", $hidden === $approve(2, 3) && $hidden === $outside);
    $refused('a tied host that a plugin refuses', $approve(2, 1, ['refuse' => 1]), $notOne, 409);
    // The rule of one host. It answers "no" for a failed read.
    // The API answers its own text for a 500.
    $refused(
        'a failed read of the sites',
        $approve(2, 1, ['fail' => 'COUNT(*) AS `cnt` FROM `siteHostMembers`']),
        'page' === $way ? 'FOG could not read the hosts of this request.' : 'An internal error occurred.',
        500
    );
    $got = $approve(2, 1);
    $t->check("$way, a tied host of the person's site: approved, got " . json_encode($got), 'issued 1' === $row());

    // The dialog showed 1 and 3, and somebody corrects a MAC before the click.
    $seed($tied, ["DELETE FROM `hostMAC` WHERE `hmHostID` = 3"]);
    $before = $stored();
    $refused('the tie is gone and the host no longer matches', $approve(1, 3), 'Open "Select host" again.', 409);
    $got = $approve(1, 1);
    $t->check("$way, the tie is gone and the host matches: approved, got " . json_encode($got), 'issued 1' === $row());

    $seed($tied, ["UPDATE `hostAgents` SET `haFingerprint` = 'f3' WHERE `haHostID` = 2"]);
    $before = $stored();
    $refused('the key is the seat of another host', $approve(1, 1), 'page' === $way ? 'The key of this agent belongs to another host.' : 'enrollment_key_bound_elsewhere', 409);

    $seed($tied + ['_directoryIdentity' => ['required' => true]]);
    $before = $stored();
    $refused('an agent with the directory feature', $approve(1, 1), 'its MAC addresses must name one host first', 409);

    $seed($tied, ["UPDATE `agentEnrollment` SET `aeReason` = 'no-mac' WHERE `aeID` = 3"]);
    $before = $stored();
    $refused('a request with another reason', $approve(1, 1), $notOne, 409);

    // Request 1 names host 1.
    $seed($tied, ["UPDATE `agentEnrollment` SET `aeHostname` = 'desk-7' WHERE `aeID` = 1"]);
    $before = $stored();
    $refused('a request that has a host never moves', $approve(1, 3, [], 1), 'This request names another host now.', 409);
    $got = $approve(1, 1, [], 1);
    $t->check("$way, the host that the request has: approved, got " . json_encode($got), $got[0] < 300 && 'issued' === $pdo->query('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 1')->fetchColumn());
}

// ---- the API alone.
$seed($tied);
foreach (['1x', '%', [1], true, 1.5] as $bad) {
    $got = $ways['API'](1, $bad);
    $t->check('API, hostID ' . json_encode($bad) . ': 400, got ' . json_encode($got), 400 === $got[0] && 'pending 0' === $row());
}

// ---- the dialog.
$more = [
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (3, '02:00:00:00:00:b3', 0)",
    "UPDATE `inventory` SET `iSysSerial` = 'AAA-1', `iCaseAsset` = 'Default string' WHERE `iHostID` = 1",
    "INSERT INTO `inventory` (`iHostID`, `iSysSerial`) VALUES (3, 'aaa-7')",
];
$seed($tied + ['system_serial' => 'AAA-7', 'chassis_asset' => 'A-1'], $more);
$before = $stored();
$got = $dialog();
// The serial decides this one: host 3 is the answer that a poll gives too.
$t->check('the dialog: the firmware settles it, got ' . json_encode($got['names']), [3 => 'north-2'] === $got['names'] && true === $got['selectable']);
$seed($tied + ['system_serial' => 'AAA-9', 'chassis_asset' => 'A-1'], $more);
$before = $stored();
$got = $dialog();
$t->check('the dialog: both tied hosts, got ' . json_encode($got['names']), [1 => 'north-1', 3 => 'north-2'] === $got['names'] && true === $got['selectable']);
$t->check('the dialog names the computer', 'desk-7' === ($got['computer'] ?? ''));
$values = [];
foreach ((array)($got['hosts'] ?? []) as $host) {
    foreach ($host['values'] as $value) {
        $values[$host['id'] . ' ' . $value['field'] . ' ' . $value['computer'] . '|' . $value['host']] = $value['result'];
    }
}
foreach (
    [
        '1 mac 02:00:00:00:00:a1|02:00:00:00:00:a1' => 'match',
        '1 mac 02:00:00:00:00:a3|' => 'unknown',
        '3 mac |02:00:00:00:00:b3' => 'unknown',
        '1 system_serial AAA-9|AAA-1' => 'differs',
        '1 system_uuid |' => 'unknown',
    ] as $key => $result
) {
    $t->check("the dialog: $key is $result, got " . json_encode($values[$key] ?? null), $result === ($values[$key] ?? null));
}
$asset = array_filter($values, static function ($key) {
    return 0 === strpos($key, '1 chassis_asset');
}, ARRAY_FILTER_USE_KEY);
$t->check('a placeholder of the firmware is not known: ' . json_encode($asset), ['unknown'] === array_values($asset));
$t->check('the dialog writes nothing', $before === $stored());

$seed($crossSite);
$got = $dialog(2);
$t->check('a person of one site sees no host of the other, got ' . json_encode($got['names']), [1 => 'north-1'] === $got['names']);
$got = $dialog(1, ['fail' => 'FROM `hostMAC`']);
$t->check("a failed read is an error, got {$got['status']} {$got['error']}", 500 === $got['status'] && false === strpos($got['error'], 'this read fails'));

$seed(['macs' => ['02:00:00:00:00:a2']]);
$got = $dialog();
$t->check('no tie and one host: it is offered', [2 => 'south-1'] === $got['names'] && true === $got['selectable']);
$hidden = $dialog(2);
$seed(['macs' => ['02:00:00:00:00:cc']]);
$none = $dialog(2);
$t->check('a hidden host reads as no host: ' . $hidden['text'], $hidden === $none && [] === $none['names'] && false === $none['selectable'] && '' !== $none['text']);
$got = $dialog();
$t->check('nothing matches: ' . $got['text'], [] === $got['names'] && false !== strpos($got['text'], 'No host matches this computer now.'));

$seed(['macs' => ['02:00:00:00:00:cc']], ["INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '02:00:00:00:00:cc', 1)"]);
$got = $dialog();
$t->check('a pending host holds the MAC: ' . $got['text'], [] === $got['names'] && false !== strpos($got['text'], 'belongs to a pending host'));

$many = [];
for ($i = 0; $i < 65; $i++) {
    $many[] = sprintf('02:00:00:00:01:%02x', $i);
}
foreach ([[], ['_directoryIdentity' => ['required' => true]]] as $kind) {
    $seed(['macs' => $many] + $kind);
    $got = $dialog();
    $t->check('too many MACs: ' . $got['text'], [] === $got['names'] && false !== strpos($got['text'], 'more than 64 MAC addresses'));
}

$seed($tied + ['_directoryIdentity' => ['required' => true]]);
$got = $dialog();
$t->check('the directory feature: the hosts show, got ' . json_encode($got['names']), [1 => 'north-1', 3 => 'north-2'] === $got['names']);
$t->check('and none can be selected: ' . $got['text'], false === $got['selectable'] && Enrollment::directoryText() === $got['text']);
$seed(
    ['macs' => ['02:00:00:00:00:a1'],'system_serial' => 'BBB-2', '_directoryIdentity' => ['required' => true]],
    ["UPDATE `inventory` SET `iSysSerial` = 'BBB-2' WHERE `iHostID` = 2", "UPDATE `inventory` SET `iSysSerial` = 'BBB-1' WHERE `iHostID` = 1"]
);
$got = $dialog();
$t->check('the firmware names another host than the MAC: ' . json_encode($got['names']) . $got['text'], false === $got['selectable'] || [2 => 'south-1'] === $got['names']);

$seed($tied, ["UPDATE `agentEnrollment` SET `aeHostID` = 1 WHERE `aeID` = 3"]);
$got = $dialog();
$t->check('a request that has a host by now is refused', 409 === $got['status'] && '' !== $got['error']);

$t->finish();
