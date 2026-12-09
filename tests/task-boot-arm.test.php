<?php
/**
 * TaskBootArm: the first IP that boots a task owns its FOS secrets (#2607).
 *
 * THE RISK. A computer that copies a host's MAC can ask for the task's
 * report token, because boot.php and hostinfo.php identify a computer by MAC
 * alone. If any IP could re-arm a task, a copier could take the secrets back
 * from the real host over and over, and nothing would show it. So the first
 * IP owns the task, a different IP never changes it, and every outcome is
 * logged.
 *
 * WHAT THIS PINS, by running the real TaskBootArm against the one-table
 * stand-in of tests/lib/boot-arm-table.php. The stand-in READS the SQL and
 * evaluates its WHERE, so a guard the code leaves out of a statement changes
 * the answer:
 *   - a task with no boot: the first IP owns it (`arm: owned`);
 *   - another IP never changes BootIP or SecretsServed, and the log names the
 *     owner (`arm refused: task owned by <IP>`);
 *   - the same IP on a new boot re-arms: SecretsServed goes back to 0;
 *   - the same IP on a request that is not a new boot changes nothing;
 *   - release goes to the boot IP, once for each arm, and not to another IP
 *     or a task with no boot;
 *   - an empty IP or a task id below 1 arms and releases nothing;
 *   - a database that throws arms nothing and does not throw out of arm();
 *   - no log line holds more than the host, the task, the IP and the result,
 *     and a hostile host name cannot add a line;
 *   - the default log goes to faults-web.log's writer (FOGBase::logFault()),
 *     under the faults directory that the Log Viewer lists.
 *
 * Usage: php tests/task-boot-arm.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\TaskBootArm;
use FOG\Util\FOGLogPaths;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/boot-arm-table.php';

FogTestHarness::boot('task-boot-arm');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$table = new BootArmTable();
$table->addTask(7);
$db->responder = function ($sql, $params) use ($table, $db) {
    return $table->answer($sql, $params, $db);
};

$lines = [];
$io = [
    'log' => function (string $line) use (&$lines): void {
        $lines[] = $line;
    },
    'now' => function (): int {
        return 1000;
    },
];
$arm = function (int $id, string $ip, bool $new, string $who = 'lab-12') use (&$io) {
    return TaskBootArm::arm($id, $ip, $new, $who, $io);
};
$last = function () use (&$lines): string {
    return (string)end($lines);
};

// --- the first IP owns the task -------------------------------------------------
$t->check('the first IP owns a task', 'owned' === $arm(7, '10.0.0.5', true));
$row = $table->row(7);
$t->check(
    'BootIP and BootTime are set, SecretsServed is 0',
    '10.0.0.5' === $row['taskBootIP'] && 1000 === $row['taskBootTime']
    && 0 === $row['taskSecretsServed']
);
$t->check(
    'the log says arm: owned, with the host, the task and the IP',
    'FOG bootarm: host lab-12 task 7 ip 10.0.0.5: arm: owned' === $last()
);

// --- another IP never changes it ------------------------------------------------
$table->addTask(7);
$arm(7, '10.0.0.5', true);
$io['now'] = function (): int {
    return 2000;
};
$count = count($lines);
$t->check(
    'another IP is refused, new boot or not',
    'refused' === $arm(7, '10.0.0.9', true) && 'refused' === $arm(7, '10.0.0.9', false)
);
$row = $table->row(7);
$t->check(
    'the refused IP changed neither BootIP nor BootTime',
    '10.0.0.5' === $row['taskBootIP'] && 1000 === $row['taskBootTime']
);
$t->check(
    'the log names the owner: arm refused: task owned by 10.0.0.5',
    count($lines) === $count + 2
    && 'FOG bootarm: host lab-12 task 7 ip 10.0.0.9: arm refused: task owned by 10.0.0.5' === $last()
);
// SecretsServed must survive the refused IP once the secrets went out.
$t->check(
    'release goes to the owner',
    '' === TaskBootArm::release(7, '10.0.0.5')
    && 1 === $table->row(7)['taskSecretsServed']
);
$arm(7, '10.0.0.9', true);
$t->check(
    'a refused arm does not reset SecretsServed',
    1 === $table->row(7)['taskSecretsServed']
);

// --- the same IP: a new boot re-arms, another request does not ------------------
$t->check('the same IP, not a new boot: same', 'same' === $arm(7, '10.0.0.5', false));
$t->check(
    'the same IP, not a new boot: SecretsServed stays 1',
    1 === $table->row(7)['taskSecretsServed'] && 1000 === $table->row(7)['taskBootTime']
);
$t->check('the same IP, a new boot: rearmed', 'rearmed' === $arm(7, '10.0.0.5', true));
$row = $table->row(7);
$t->check(
    'a new boot sets SecretsServed to 0 and BootTime to now',
    0 === $row['taskSecretsServed'] && 2000 === $row['taskBootTime']
    && '10.0.0.5' === $row['taskBootIP']
);
$t->check(
    'the log says arm: re-armed',
    'FOG bootarm: host lab-12 task 7 ip 10.0.0.5: arm: re-armed' === $last()
);

// --- release --------------------------------------------------------------------
$t->check(
    'release to another IP is refused with the owner named',
    'not the boot IP (owner 10.0.0.5)' === TaskBootArm::release(7, '10.0.0.9')
    && 0 === $table->row(7)['taskSecretsServed']
);
$t->check('release to the owner goes out', '' === TaskBootArm::release(7, '10.0.0.5'));
$t->check(
    'a second release of one arm is refused',
    'already released' === TaskBootArm::release(7, '10.0.0.5')
);
$table->addTask(8);
$t->check(
    'a task with no boot releases nothing',
    'no boot' === TaskBootArm::release(8, '10.0.0.5')
);
$t->check(
    'no row, an empty IP and a task id below 1 release nothing',
    'no boot' === TaskBootArm::release(99, '10.0.0.5')
    && 'no boot' === TaskBootArm::release(7, '')
    && 'no boot' === TaskBootArm::release(0, '10.0.0.5')
);
$t->check(
    'an empty IP never arms',
    'skipped' === $arm(8, '', true) && '' === $table->row(8)['taskBootIP']
);
$t->check(
    'a task id below 1 never arms',
    'skipped' === $arm(0, '10.0.0.5', true)
);

// --- the guards hold when the server counts matched rows ------------------------
// MYSQL_ATTR_FOUND_ROWS makes rowCount() count matched rows. The WHERE alone
// must then keep a second release out.
$table->matched = true;
$table->addTask(10);
$arm(10, '10.0.0.5', true);
$releases = [];
foreach ([1, 2] as $attempt) {
    $releases[] = TaskBootArm::release(10, '10.0.0.5');
}
$t->check(
    'matched-row counting: one release goes out, the second is refused',
    ['', 'already released'] === $releases
);
$t->check(
    'matched-row counting: a second IP cannot take an owned task',
    'refused' === $arm(10, '10.0.0.9', true)
    && '10.0.0.5' === $table->row(10)['taskBootIP']
);
$table->matched = false;

// --- FOG_FOS_SECRETS_REQUIRE_BOOT_IP = 0 ----------------------------------------
// The IP condition goes. The task must still be armed and unserved.
$off = ['matchBootIp' => function (): bool {
    return false;
}];
$table->addTask(20, '10.0.0.5');
$t->check(
    'match off: another IP releases once, and the boot IP is reported',
    '' === TaskBootArm::release(20, '10.0.0.9', $off)
    && '10.0.0.5' === TaskBootArm::differsFrom(20, '10.0.0.9', $off)
    && 1 === $table->row(20)['taskSecretsServed']
);
$t->check(
    'match off: a second release from any IP is refused',
    'already released' === TaskBootArm::release(20, '10.0.0.9', $off)
    && 'already released' === TaskBootArm::release(20, '10.0.0.5', $off)
);
$table->addTask(21, '10.0.0.5');
$t->check(
    'match off: the boot IP releases, and nothing is reported as differing',
    '' === TaskBootArm::release(21, '10.0.0.5', $off)
    && null === TaskBootArm::differsFrom(21, '10.0.0.5', $off)
);
$table->addTask(22);
$t->check(
    'match off: a task that no boot armed releases nothing',
    'no boot' === TaskBootArm::release(22, '10.0.0.9', $off)
    && 0 === $table->row(22)['taskSecretsServed']
);
$table->addTask(23, '10.0.0.5');
$t->check(
    'match off: the arm of a second IP changes nothing and logs the other wording',
    'refused' === TaskBootArm::arm(23, '10.0.0.9', true, 'lab-12', $off + $io)
    && '10.0.0.5' === $table->row(23)['taskBootIP']
    && 'FOG bootarm: host lab-12 task 7 ip 10.0.0.9: arm: other IP 10.0.0.9, owner 10.0.0.5 (boot IP match off)'
        === str_replace('task 23', 'task 7', $last())
);
$on = ['matchBootIp' => function (): bool {
    return true;
}];
$table->addTask(24, '10.0.0.5');
$t->check(
    'match on: another IP is refused, and the arm keeps the theft wording',
    'not the boot IP (owner 10.0.0.5)' === TaskBootArm::release(24, '10.0.0.9', $on)
    && 'refused' === TaskBootArm::arm(24, '10.0.0.9', true, 'lab-12', $on + $io)
    && false !== strpos($last(), 'arm refused: task owned by 10.0.0.5')
);
$t->check(
    'match on: differsFrom is null',
    null === TaskBootArm::differsFrom(24, '10.0.0.9', $on)
);
$t->check(
    'a seam that throws keeps the match on (fail closed)',
    'not the boot IP (owner 10.0.0.5)' === TaskBootArm::release(
        24,
        '10.0.0.9',
        ['matchBootIp' => function (): bool {
            throw new \RuntimeException('no setting');
        }]
    )
);
// The default seam reads the setting: only a stored 0 turns the match off.
$settingRows = [];
$db->responder = function ($sql, $params) use ($table, $db, &$settingRows) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return $settingRows;
    }
    return $table->answer($sql, $params, $db);
};
$readSeam = TaskBootArm::defaultIo()['matchBootIp'];
$cases = [
    'a stored 0' => [[['settingKey' => 'FOG_FOS_SECRETS_REQUIRE_BOOT_IP', 'settingValue' => '0']], false],
    'a stored 1' => [[['settingKey' => 'FOG_FOS_SECRETS_REQUIRE_BOOT_IP', 'settingValue' => '1']], true],
    'a stray value' => [[['settingKey' => 'FOG_FOS_SECRETS_REQUIRE_BOOT_IP', 'settingValue' => 'off']], true],
    'no row' => [[], true],
];
foreach ($cases as $name => [$rows, $expect]) {
    $settingRows = $rows;
    // The settings cache is per process: clear the key between cases.
    $ref = new \ReflectionProperty(\FOG\Base\FOGBase::class, '_settingsCache');
    $ref->setAccessible(true);
    $ref->setValue(null, []);
    $t->check("the default seam reads $name", $expect === $readSeam());
}
$db->responder = function ($sql, $params) use ($table, $db) {
    return $table->answer($sql, $params, $db);
};

// --- a database that throws -----------------------------------------------------
$db->responder = function ($sql, $params) {
    throw new \RuntimeException('database gone');
};
$count = count($lines);
$t->check(
    'a database that throws: arm() returns skipped and logs the failure',
    'skipped' === $arm(8, '10.0.0.5', true)
    && count($lines) === $count + 1
    && false !== strpos($last(), 'arm failed')
);
$t->check(
    'a database that throws: release() refuses',
    'database error' === TaskBootArm::release(8, '10.0.0.5')
);
$db->responder = function ($sql, $params) use ($table, $db) {
    return $table->answer($sql, $params, $db);
};

// --- the log line ---------------------------------------------------------------
$line = TaskBootArm::line('fossecrets', 7, "evil\n[2026] FOG fossecrets: released", '10.0.0.5', 'released');
$t->check(
    'a hostile host name cannot add a line or a second field',
    false === strpos($line, "\n")
    && 1 === preg_match('/^FOG fossecrets: host [^\n]{1,64} task 7 ip 10\.0\.0\.5: released$/', $line)
);
$t->check(
    'a host name is cut to 64 characters',
    strlen(TaskBootArm::line('bootarm', 1, str_repeat('a', 500), '10.0.0.5', 'x')) < 140
);
$t->check(
    'an unknown host and task print a dash',
    'FOG bootarm: host - task - ip -: x' === TaskBootArm::line('bootarm', 0, '', '', 'x')
);

// --- the default log reaches faults-web.log -------------------------------------
$faults = FOG_LOG_DIR . '/faults';
@mkdir($faults, 0700, true);
$table->addTask(9);
TaskBootArm::arm(9, '10.0.0.7', true, 'lab-9');
$file = $faults . '/faults-service.log';
$logged = (string)@file_get_contents($file);
$t->check(
    'the default log is FOGBase::logFault(): a stamped line in the faults directory',
    1 === preg_match(
        '/^\[[\d\- :]+\] FOG bootarm: host lab-9 task 9 ip 10\.0\.0\.7: arm: owned$/m',
        $logged
    )
);
$t->check(
    "the faults directory is one the Log Viewer lists (FOGLogPaths)",
    in_array(FOGLogPaths::FOG_LINK . '/faults', FOGLogPaths::directories(), true)
);

$t->finish();
