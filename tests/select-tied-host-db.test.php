<?php
/**
 * An admin selects the host of an agent request whose MACs tie between hosts,
 * on the Pending Agents page and over the API (#4510).
 *
 * THE RISK. The selected host gets the key of the agent. A host outside the
 * tie, or one that the person may not see, must never get it, and the answer
 * must not tell the two apart. A failed read is no permission. A request whose
 * MACs name a host of another site is not there for the person (#4519). A
 * plugin can hide one host of a request that is there.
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

if (getenv('SELECT_TIED_LOG')) {
    ini_set('error_log', (string)getenv('SELECT_TIED_LOG'));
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
$log = $work . '/error.log';
putenv('SELECT_TIED_LOG=' . $log);
/** The log lines since the last call. */
$logged = static function () use ($log) {
    $text = is_file($log) ? (string)file_get_contents($log) : '';
    file_put_contents($log, '');

    return $text;
};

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
$dialog = static function ($user = 1, array $more = [], $id = 3) use ($pdo) {
    $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
        'kind' => 'page', 'class' => HostManagement::class, 'method' => 'getPendingAgentHosts', 'get' => ['enrollment' => (string)$id],
    ]);
    $answer = (array)json_decode($got['body'], true);

    return ['status' => $got['status'], 'names' => array_column($answer['hosts'] ?? [], 'name', 'id')] + $answer + ['text' => '', 'selectable' => null, 'error' => ''];
};
/**
 * Each way answers [status, the text of a refusal]. The page sends the hosts
 * that the dialog shows now, or `compared`. The API sends no list.
 */
$ways = [
    'page' => static function ($user, $select, array $more = [], $id = 3) use ($pdo, $dialog) {
        $lists = ['pending' => [$id], 'hosts' => [$id => $more['shown'] ?? 0]];
        if (null !== $select) {
            $lists['select'] = [$id => $select];
            $lists['compared'] = [$id => $more['compared']
                ?? array_keys($dialog($user, array_intersect_key($more, ['refuse' => 1]))['names'])];
        }
        $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
            'kind' => 'page', 'class' => HostManagement::class, 'method' => 'pendingAgentsAjax',
            'post' => ['approvepending' => 1], 'lists' => $lists,
        ]);

        return [$got['status'], (string)(json_decode($got['body'], true)['error'] ?? $got['body'])];
    },
    'API' => static function ($user, $select, array $more = [], $id = 3) use ($pdo) {
        $got = siteWalkRun(__FILE__, $pdo, $user, $more + [
            'kind' => 'route', 'api' => true, 'cgi' => true, 'method' => 'agentEnrollmentDecide', 'args' => [$id, 'approve'],
            'body' => json_encode((object)(null === $select ? [] : ['hostID' => $select])),
        ]);

        return [$got['status'], (string)(json_decode($got['body'], true)['error'] ?? $got['body'])];
    },
];

$notOne = 'This host cannot be selected for the request.';
// What is stored before a refusal.
$before = $stored();
foreach ($ways as $way => $approve) {
    // A refusal of the page names the computer.
    $has = static function (array $got, $text) use ($way) {
        return false !== strpos($got[1], $text) && ('page' !== $way || false !== strpos($got[1], 'desk-7: '));
    };
    $refused = static function ($what, array $got, $text, $status) use ($t, $way, $has, $stored, &$before) {
        // The page knows two codes: a refusal, and a fault of the server.
        $t->check("$way, $what: refused, got " . json_encode($got), $has($got, $text) && ('page' === $way && $status < 500 ? 400 : $status) === $got[0]);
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
    $missing = $approve(2, 1, [], 4711);
    foreach (['the host of the own site' => 1, 'the host of the other site' => 2, 'no host' => null] as $what => $select) {
        $got = $approve(2, $select);
        $t->check(
            "$way, a tie with a host of another site, $what: as a missing request, got " . json_encode($got),
            404 === $got[0] && $got === $missing && $before === $stored()
        );
    }

    $seed($tied);
    $before = $stored();
    $hidden = $approve(2, 1, ['refuse' => 1]);
    $refused('a tied host that a plugin refuses', $hidden, $notOne, 409);
    $t->check("$way: a hidden host reads as one outside the tie", $hidden === $approve(2, 2) && $hidden === $outside);
    // The rule of one host. It answers "no" for a failed read.
    $logged();
    $refused(
        'a failed read of the sites',
        $approve(2, 1, ['fail' => 'COUNT(*) AS `cnt` FROM `siteHostMembers`']),
        'An internal error occurred.',
        500
    );
    $text = $logged();
    $t->check("$way, a failed read of the sites: it is in the log, got " . substr($text, 0, 200), false !== strpos($text, 'an enrollment or its hosts could not be read'));
    $got = $approve(2, 1);
    $t->check("$way, a tied host of the person's site: approved, got " . json_encode($got), 'issued 1' === $row());

    // The dialog showed 1 and 3, and somebody corrects a MAC before the click.
    $seed($tied, ["DELETE FROM `hostMAC` WHERE `hmHostID` = 3"]);
    $before = $stored();
    $refused('the tie is gone and the host no longer matches', $approve(1, 3), 'Open "Select host" again.', 409);
    $got = $approve(1, 1);
    $t->check("$way, the tie is gone and the host matches: approved, got " . json_encode($got), 'issued 1' === $row());

    // The dialog showed host 1 alone, and host 3 joins before the click.
    $joins = "UPDATE `hostMAC` SET `hmMAC` = '02:00:00:00:00:b9' WHERE `hmHostID` = ";
    $two = ['macs' => ['02:00:00:00:00:a1', '02:00:00:00:00:b9']];
    $seed($two, [$joins . 3]);
    $before = $stored();
    if ('page' === $way) {
        $refused('a second host joined after the dialog', $approve(1, 1, ['compared' => [1]]), $notOne, 409);
        $refused('the page sent no hosts', $approve(1, 1, ['compared' => []]), $notOne, 409);
        $got = $approve(2, 1, ['compared' => [1], 'refuse' => 3]);
        $t->check('page, a hidden host joined: nothing tells it, got ' . json_encode($got), 'issued 1' === $row());
    } else {
        $got = $approve(1, 1);
        $t->check('API: it checks no list, got ' . json_encode($got), 'issued 1' === $row());
    }

    // The load of the host just before the signature. Request 1 has host 1.
    foreach (
        [
            'the host' => 'WHERE `hostID`=:id',
            'the maintenance mark' => 'SELECT hostMaintenanceOnly FROM hosts WHERE hostID',
        ] as $what => $sql
    ) {
        $seed($tied);
        $before = $stored();
        $logged();
        $got = $approve(1, null, ['fail' => $sql, 'shown' => 1], 1);
        $text = $logged();
        $t->check(
            "$way, a failed read of $what: 500, in the log, nothing written, got " . json_encode($got),
            500 === $got[0] && false !== strpos($got[1], 'An internal error occurred.')
            && false !== strpos($text, 'FOG API ') && $before === $stored()
        );
        // `instance` is a field of the API answer: the page does not name it.
        $t->check(
            "$way, a failed read of $what: the text is for its reader, got {$got[1]}",
            'page' === $way
            ? false !== strpos($got[1], 'Give the reference to your administrator.') && false === strpos($got[1], 'instance')
            : 'An internal error occurred. Quote the reference in instance to the administrator.' === $got[1]
        );
    }
    $pdo->exec('UPDATE `agentEnrollment` SET `aeHostID` = 99 WHERE `aeID` = 1');
    $got = $approve(1, null, ['shown' => 99], 1);
    $t->check(
        "$way, a host that is gone: a refusal, got " . json_encode($got),
        ('page' === $way ? 400 : 409) === $got[0] && false !== strpos($got[1], 'no longer exists')
    );

    // A write that the database refuses.
    foreach (['the row' => "NEW.`aeState` = 'issued' AND NEW.`aeCert` = ''", 'the certificate' => "NEW.`aeCert` <> ''"] as $what => $when) {
        $seed($tied);
        $before = $stored();
        $pdo->exec(
            "CREATE TRIGGER `tied_refuse` BEFORE UPDATE ON `agentEnrollment` FOR EACH ROW BEGIN IF $when THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tied'; END IF; END"
        );
        $got = $approve(1, 1);
        $pdo->exec('DROP TRIGGER `tied_refuse`');
        $audit = (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'agent.enroll'")->fetchColumn();
        $t->check(
            "$way, a selection, $what is not stored: 500, nothing written, $audit audit lines, got " . json_encode($got),
            500 === $got[0] && $before === $stored() && 0 === $audit
        );
    }

    // The request row itself, for a selection and for an approval.
    $seed($tied);
    $before = $stored();
    foreach (['a selection' => [1, 3], 'an approval' => [null, 1]] as $what => list($select, $id)) {
        $logged();
        $got = $approve(1, $select, ['fail' => 'FROM `agentEnrollment`', 'compared' => [1, 3]], $id);
        $text = $logged();
        $t->check(
            "$way, $what, a failed read of the request: 500, in the log, nothing written, got " . json_encode($got),
            500 === $got[0] && false !== strpos($got[1], 'An internal error occurred.')
            && false === strpos($got[1], 'this read fails') && false !== strpos($text, 'FOG API ') && $before === $stored()
        );
        $got = $approve(1, $select, ['compared' => []], 4711);
        $t->check(
            "$way, $what, no such request: " . json_encode($got),
            'page' === $way
                ? 400 === $got[0] && false !== strpos($got[1], 'Request 4711: This request no longer waits.')
                : 404 === $got[0]
        );
    }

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

// ---- the page alone: the check of the directory identity could not read.
$seed(['macs' => ['02:00:00:00:00:a1'], '_directoryIdentity' => ['required' => true]], ['UPDATE `agentEnrollment` SET `aeHostID` = 1 WHERE `aeID` = 3']);
$logged();
$got = siteWalkRun(__FILE__, $pdo, 1, [
    'kind' => 'page', 'class' => HostManagement::class, 'method' => 'pendingAgentsAjax', 'fail' => 'FROM `hosts`',
    'post' => ['approvepending' => 1], 'lists' => ['pending' => [3], 'hosts' => [3 => 1]],
]);
$text = $logged();
$t->check(
    "page, a failed read of the identity: 500 and in the log, got {$got['status']} {$got['body']}",
    500 === $got['status'] && false !== strpos($got['body'], 'An internal error occurred.')
    && false === strpos($got['body'], 'identity_unread') && false !== strpos($text, 'identity_unread') && 'pending 1' === $row()
);
$got = (array)json_decode($got['body'], true);
$t->check(
    'page, with the reference that the text asks for',
    'server.internal' === ($got['code'] ?? '') && 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/', $got['instance'] ?? '', $m)
    && false !== strpos($text, $m[1])
);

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
$gone = $dialog(2, [], 4711);
unset($got['instance'], $gone['instance']);
$t->check('a tie with a host of another site: as a missing request, got ' . json_encode($got), 404 === $got['status'] && [] === $got['names'] && $got === $gone);
$logged();
$got = $dialog(1, ['fail' => 'FROM `hostMAC`']);
$text = $logged();
$t->check("a failed read is an error, got {$got['status']} {$got['error']}", 500 === $got['status'] && false === strpos($got['error'], 'this read fails'));
// $.apiErrorText() makes the reference of the dialog from these two fields.
$t->check(
    'and the answer has the reference of the log, got ' . json_encode($got),
    in_array($got['code'] ?? '', ['server.internal', 'server.database'], true)
    && 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/', $got['instance'] ?? '', $m)
    && false === strpos($got['error'], $m[1]) && false !== strpos($text, 'FOG API ' . $m[1])
);

$logged();
$got = $dialog(1, ['fail' => 'FROM `agentEnrollment`']);
$text = $logged();
$t->check(
    "a failed read of the request: 500 and in the log, got {$got['status']} {$got['error']}",
    500 === $got['status'] && false !== strpos($got['error'], 'An internal error occurred.') && false !== strpos($text, 'FOG API ')
);
// The dialog shows this text itself, so it holds the reference, once.
$t->check(
    'and the text has the reference of the log',
    1 === preg_match('/\nReference: ([0-9a-f]{32})$/', $got['error'], $m)
    && false !== strpos($text, 'FOG API ' . $m[1]) && !isset($got['instance'])
);
$got = $dialog(1, [], 4711);
$t->check("no such request: got {$got['status']} {$got['error']}", 404 === $got['status']);

// A person whose sites limit them must not learn that a hidden host is there.
// A plugin hides host 3.
$directory = ['_directoryIdentity' => ['required' => true]];
$second = "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '02:00:00:00:00:a4', 1)";
$gone = 'DELETE FROM `hostMAC` WHERE `hmHostID` = 3';
foreach (
    [
        'a tie, one host shown' => $tied,
        'a tie, two hosts shown' => ['macs' => ['02:00:00:00:00:a1', '02:00:00:00:00:a3', '02:00:00:00:00:a4']],
        'a tie, the directory feature' => $tied + $directory,
    ] as $what => $identity
) {
    $seed($identity, [$second]);
    $with = $dialog(2, ['refuse' => 3]);
    $seed($identity, [$second, $gone]);
    $without = $dialog(2, ['refuse' => 3]);
    $t->check("$what: the same with and without the hidden host, got " . json_encode([$with, $without]), 200 === $with['status'] && $with === $without);
    $t->check("$what: the text says what is shown", false !== strpos($with['text'], 'FOG shows only the hosts that you can reach.'));
    $t->check("$what: can one be selected", $with['selectable'] === (!isset($identity['_directoryIdentity']) && [] !== $with['names']));
}

// An agent makes a pending host with no login.
$seed(['macs' => ['02:00:00:00:00:a1', '02:00:00:00:00:a4']], ["INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '02:00:00:00:00:a4', 1)"]);
$got = $dialog();
$t->check('a pending host is marked, got ' . json_encode($got['hosts'] ?? null), [1 => false, 4 => true] === array_column($got['hosts'] ?? [], 'pending', 'id'));
$ways['page'](1, 4);
$t->check('and the approval accepts it', 'issued 4' === $row() && '0' === (string)$pdo->query('SELECT `hostPending` FROM `hosts` WHERE `hostID` = 4')->fetchColumn());

$seed(['macs' => ['02:00:00:00:00:a2']]);
$got = $dialog();
$t->check('no tie and one host: it is offered', [2 => 'south-1'] === $got['names'] && true === $got['selectable']);
$hidden = $dialog(2);
$seed(['macs' => ['02:00:00:00:00:cc']]);
$none = $dialog(2);
unset($hidden['instance'], $none['instance']);
$t->check('a host of another site reads as no host, got ' . json_encode($hidden), $hidden === $none && 404 === $none['status']);
$seed(['macs' => ['02:00:00:00:00:a3']]);
$got = $dialog(2, ['refuse' => 3]);
$t->check('a hidden host alone: none is offered, got ' . $got['text'], [] === $got['names'] && false === $got['selectable'] && '' !== $got['text']);
$seed(['macs' => ['02:00:00:00:00:cc']]);
$got = $dialog();
$t->check('nothing matches: ' . $got['text'], [] === $got['names'] && false !== strpos($got['text'], 'No host matches this computer now.'));

foreach (['the directory feature' => $directory, 'no directory feature' => []] as $what => $more) {
    $seed(['macs' => ['02:00:00:00:00:cc']] + $more, ["INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '02:00:00:00:00:cc', 1)"]);
    $got = $dialog();
    $t->check(
        "a pending host holds the MAC, $what: " . $got['text'],
        [] === $got['names'] && false === $got['selectable'] && false !== strpos($got['text'], 'belongs to a pending host')
    );
}

// A temporary maintenance host gives the MAC back without an admin.
$pdo->exec('UPDATE `hosts` SET `hostMaintenanceOnly` = 1 WHERE `hostID` = 4');
$got = $dialog();
$t->check('a maintenance host holds the MAC: ' . $got['text'], [] === $got['names'] && false !== strpos($got['text'], 'No host matches this computer now.'));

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
$t->check(
    'the firmware names host 2, and the serial of host 1 shows that its MAC is on a shared adapter: ' . json_encode($got['names']) . $got['text'],
    true === $got['selectable'] && [2 => 'south-1'] === $got['names'] && false !== strpos($got['text'], 'One host matches this computer now.')
);
$pdo->exec("UPDATE `inventory` SET `iSysSerial` = '' WHERE `iHostID` = 1");
$got = $dialog();
$t->check(
    'the firmware names another host than the MAC: ' . json_encode($got['names']) . $got['text'],
    false === $got['selectable'] && [] === $got['names'] && false !== strpos($got['text'], 'or another host than its MAC address')
);

$seed($tied, ["UPDATE `agentEnrollment` SET `aeHostID` = 1 WHERE `aeID` = 3"]);
$got = $dialog();
$t->check('a request that has a host by now is refused', 409 === $got['status'] && '' !== $got['error']);

$t->finish();
