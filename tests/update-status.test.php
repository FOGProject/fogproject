<?php
/**
 * FOG\Util\UpdateStatus shows only values it knows from root's files (#3667).
 *
 * The updater writes update.conf, update-status.json and update-log.txt as
 * root. The version page shows them, so each value goes from a file into HTML.
 *
 * WHAT THIS PINS, on real files in a temporary directory:
 *
 *   - good files show every value;
 *   - a missing, damaged or oversized file, a symbolic link, and a file of
 *     another owner show "No information" and raise no warning;
 *   - but with no update.conf at all, automatic updates are off (#3692);
 *   - the schedule shows only when automatic updates are on;
 *   - a value of the wrong type or outside its form shows "No information",
 *     and the other values stay;
 *   - HTML in any field never reaches the page as HTML;
 *   - the raw log path in the status file is never shown;
 *   - the next timer window, in the server's time zone.
 *
 * DB-free.
 *
 * Usage: php tests/update-status.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Util\UpdateStatus;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('update-status');
FogTestHarness::fakeDb();

$t = new FogChecks();
$warnings = [];
set_error_handler(static function ($level, $message) use (&$warnings) {
    if (error_reporting() & $level) {
        $warnings[] = $message;
    }
    return true;
});

$dir = FOG_CACHE_DIR;
$conf = "$dir/update.conf";
$json = "$dir/update-status.json";
$log = "$dir/update-log.txt";
$owner = posix_geteuid();
$status = new UpdateStatus($conf, $json, $log, $owner);

$goodConf = "## Written by the FOG installer -- DO NOT EDIT.\nchannel=beta\nfos_channel=latest\nenabled=1\n";
$goodJson = [
    'started' => '2026-12-23T09:05:00Z',
    'ended' => '2026-12-23T09:12:00Z',
    'version_before' => '1.9.0-beta.10',
    'version_after' => '1.9.0-beta.11',
    'channel' => 'beta',
    'result' => 'failure',
    'detail' => 'exit status 4',
    'last_success_ended' => '2026-12-22T09:10:00Z',
    'last_success_version' => '1.9.0-beta.9',
    'log' => '/root/fogproject/bin/error_logs/fog_update_error.log',
];
$goodLog = " * Backing up database....Done\nResult: failure (exit status 4).\n";
$write = static function ($confText, $jsonText, $logText) use ($conf, $json, $log) {
    foreach ([$conf => $confText, $json => $jsonText, $log => $logText] as $file => $text) {
        @unlink($file);
        if (null !== $text) {
            file_put_contents($file, is_array($text) ? json_encode($text) : $text);
        }
    }
};
/**
 * The visible value of each row of the box, by its label.
 *
 * @param string $html the box
 *
 * @return array<string, string>
 */
$rows = static function ($html) {
    preg_match_all('#<tr><th scope="row">(.*?)</th><td class="text-break">(.*?)</td></tr>#s', $html, $m);
    return array_combine($m[1], array_map('strip_tags', $m[2]));
};
$none = array_fill_keys(['enabled', 'channel', 'fos_channel'], '');
$noStatus = array_fill_keys(
    [
        'started', 'ended', 'last_success_ended', 'version_before', 'version_after',
        'last_success_version', 'result', 'detail'
    ],
    ''
);
$noStatusRows = [
    'Last run', 'Result', 'Version before the last run', 'Version after the last run',
    'Last successful update', 'Version of the last successful update'
];

// ------------------------------------------------------------------ good files
$write($goodConf, $goodJson, $goodLog);
$html = $status->panel();
$shown = $rows($html);
$t->check('on', 'On' === $shown['Automatic updates']);
$t->check('the FOG channel', 'Beta' === $shown['FOG channel']);
$t->check('the FOS channel', 'Latest' === $shown['FOS channel']);
$t->check(
    'on: the schedule, which names a missed run',
    'Daily, between 03:00 and 04:00 server time. A missed run starts after the next boot.' === $shown['Schedule']
);
$t->check(
    'the schedule is the one of the timer the installer writes',
    1 === preg_match(
        '/^renderUpdateTimer\(\)[^}]*"OnCalendar=\*-\*-\* 03:00"\s+echo "RandomizedDelaySec=1h"\s+echo "Persistent=true"/m',
        (string)file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh')
    )
);
$t->check(
    'the next window is known on this system',
    (is_file('/etc/localtime') && !is_link('/etc/localtime')) || 1 === preg_match('/ to 20\d\d-/', $shown['Next window'])
);
$t->check('the last run, as a time', 1 === preg_match('/^2026-12-23 .*9:12/', $shown['Last run']));
$t->check('the result with its detail', 'Failed: exit status 4' === $shown['Result']);
$t->check('the version before', '1.9.0-beta.10' === $shown['Version before the last run']);
$t->check('the version after', '1.9.0-beta.11' === $shown['Version after the last run']);
$t->check(
    'the last success is the one of the earlier run',
    1 === preg_match('/^2026-12-22 .*9:10/', $shown['Last successful update'])
    && '1.9.0-beta.9' === $shown['Version of the last successful update']
);
$t->check('the raw log path is not shown', false === strpos($html, 'error_logs'));
$t->check('no command to turn it on while it is on', false === strpos($html, '--auto-update'));
$t->check(
    'the log is in a closed section, with Copy and Download',
    1 === preg_match('#<details><summary>Update log</summary>.*Backing up database.*sub=updatelog.*Copy</button>.*</details>#s', $html)
);

$write(str_replace('enabled=1', 'enabled=0', $goodConf), ['result' => 'success'] + $goodJson, $goodLog);
$html = $status->panel();
$shown = $rows($html);
$t->check('off, with no next window', 'Off' === $shown['Automatic updates'] && 'None' === $shown['Next window']);
$t->check('off: no schedule', 'None' === $shown['Schedule']);
$t->check(
    'when it is off, the box says how root turns it on',
    false !== strpos($html, 'installfog.sh --auto-update=&lt;channel&gt;')
);
$write($goodConf, ['ended' => '2026-12-23T09:12:00Z', 'version_after' => '1.9.0-beta.11', 'result' => 'success'], null);
$t->check(
    'a success from before the last_success keys is the last success',
    ['2026-12-23T09:12:00Z', '1.9.0-beta.11'] === [$status->status()['last_success_ended'], $status->status()['last_success_version']]
);

// ------------------------------------------------------ files that say nothing
$unknown = static function ($label) use ($t, $status, $rows, $none, $noStatus, $noStatusRows) {
    $html = $status->panel();
    $shown = $rows($html);
    $bad = [];
    $rowsOfConf = ['Automatic updates', 'FOG channel', 'FOS channel', 'Schedule', 'Next window'];
    foreach (array_merge($rowsOfConf, $noStatusRows) as $row) {
        if ('No information' !== ($shown[$row] ?? null)) {
            $bad[] = $row;
        }
    }
    $t->check(
        "$label: every value is \"No information\"" . ($bad ? ' (' . implode(', ', $bad) . ')' : ''),
        !$bad && $none === $status->conf() && $noStatus === $status->status() && '' === $status->log()
    );
    $t->check(
        "$label: no log, no buttons, and still how to turn it on",
        false === strpos($html, 'updatelog') && false !== strpos($html, '--auto-update')
    );
};
// With no update.conf nothing runs, so "off" is known (#3692).
$off = ['enabled' => '0'] + $none;
$noConf = static function ($label, $reader) use ($t, $rows, $off) {
    $shown = $rows($reader->panel());
    $t->check(
        "$label: off, with no schedule and no next window",
        $off === $reader->conf()
        && ['Off', 'None', 'None'] === [$shown['Automatic updates'], $shown['Schedule'], $shown['Next window']]
    );
    $t->check(
        "$label: the channels stay \"No information\"",
        ['No information', 'No information'] === [$shown['FOG channel'], $shown['FOS channel']]
    );
};
$write(null, null, null);
$noConf('no file', $status);
$noConf('no folder', new UpdateStatus("$dir/none/fog/update.conf", $json, $log, $owner));
$t->check(
    'no files: the last run stays "No information", with no log and how to turn it on',
    $noStatus === $status->status() && '' === $status->log()
    && 'No information' === $rows($status->panel())['Last run']
    && false === strpos($status->panel(), 'updatelog') && false !== strpos($status->panel(), '--auto-update')
);
symlink("$dir/no-target", $conf);
$unknown('dangling links');
unlink($conf);
// A folder that cannot be read can hide the file. Root reads every folder.
if (0 !== $owner) {
    mkdir("$dir/closed");
    foreach ([0 => 'a closed folder', 0100 => 'a folder with no list', 0400 => 'a folder with no search'] as $mode => $label) {
        if (0400 === $mode) {
            file_put_contents("$dir/closed/update.conf", $goodConf);
        }
        chmod("$dir/closed", $mode);
        $closed = new UpdateStatus("$dir/closed/update.conf", $json, $log, $owner);
        $deeper = new UpdateStatus("$dir/closed/fog/update.conf", $json, $log, $owner);
        $t->check(
            "$label: not known to be absent",
            $none === $closed->conf() && (0400 === $mode || 0100 === $mode || $none === $deeper->conf())
        );
        chmod("$dir/closed", 0700);
    }
    unlink("$dir/closed/update.conf");
    rmdir("$dir/closed");
}
$write("channel=beta\nenabled=1\n\$(id)\n", '{"result": "success", "ended', "\x00\x01\x1b[31m");
$unknown('damaged files');
$write("\xff\xfe", '"success"', "caf\xe9\n");
$unknown('files in another format');
$write(
    $goodConf . str_repeat("# x\n", 5000),
    $goodJson + ['x' => str_repeat('x', 20000)],
    $goodLog . str_repeat('x', 262144)
);
$unknown('oversized files');
$write(null, null, null);
foreach ([$conf => $goodConf, $json => json_encode($goodJson), $log => $goodLog] as $file => $text) {
    file_put_contents("$file.real", $text);
    symlink("$file.real", $file);
}
$unknown('symbolic links');
foreach ([$conf, $json, $log] as $file) {
    unlink($file);
    mkdir($file);
}
$unknown('directories');
foreach ([$conf, $json, $log] as $file) {
    rmdir($file);
}
$write($goodConf, $goodJson, $goodLog);
$other = new UpdateStatus($conf, $json, $log, $owner + 4242);
$t->check(
    'files of another owner are not read',
    $none === $other->conf() && $noStatus === $other->status() && '' === $other->log()
);
$shown = $rows($other->panel());
$t->check(
    'a file that fails a check: not off, and no schedule',
    ['No information', 'No information'] === [$shown['Automatic updates'], $shown['Schedule']]
);
if (0 !== $owner) {
    chmod($conf, 0);
    chmod($json, 0);
    chmod($log, 0);
    $unknown('unreadable files');
}

// ------------------------------------------------------- one value that is wrong
$write($goodConf, ['ended' => 5, 'version_before' => ['x'], 'version_after' => null, 'result' => true] + $goodJson, $goodLog);
$got = $status->status();
$t->check(
    'values of the wrong type are dropped, and the others stay',
    '' === $got['ended'] . $got['version_before'] . $got['version_after'] . $got['result']
    && '1.9.0-beta.9' === $got['last_success_version'] && 'exit status 4' === $got['detail']
);
foreach ([
    'started' => ['2026-02-30T01:00:00Z', '2026-12-23 09:12:00', '2026-12-23T09:12:00Z ', 'now'],
    'version_after' => ['1.9<b>', "1.9\n", str_repeat('1', 65), ''],
    'result' => ['Success', "success\n", 'unknown'],
    'detail' => ["a\nb", "\x1b[31m", str_repeat('x', 201)],
] as $key => $values) {
    foreach ($values as $value) {
        $write($goodConf, [$key => $value] + $goodJson, $goodLog);
        $t->check("$key " . json_encode(substr($value, 0, 24)) . ' is dropped', '' === $status->status()[$key]);
    }
}
$write("channel=rc\nfos_channel=latest\nenabled=1\n", $goodJson, $goodLog);
$t->check('the candidate channel is shown (#4491)', 'rc' === $status->conf()['channel']
    && strpos($status->panel(), 'Release Candidate') !== false);
$write("channel=dev\nfos_channel=newest\nenabled=yes\n", $goodJson, $goodLog);
$t->check('channels and switches outside the fixed lists are dropped', $none === $status->conf());

$tag = '<script>alert(1)</script>"\'><img src=x onerror=alert(1)>';
$write(
    "channel=$tag\nfos_channel=$tag\nenabled=$tag\n",
    array_fill_keys(array_keys($goodJson), $tag),
    "$tag</textarea>$tag\n"
);
$html = $status->panel();
$t->check(
    'HTML in every field is not HTML in the page',
    false === strpos($html, '<script') && false === strpos($html, '<img')
    && 1 === substr_count($html, '</textarea>')
);
$write($goodConf, ['detail' => $tag] + $goodJson, $goodLog);
$html = $status->panel();
$t->check(
    'HTML in the detail is shown as text',
    false === strpos($html, '<script') && false !== strpos($html, '&lt;script&gt;')
);

// ------------------------------------------------------------- the next window
$zone = new \DateTimeZone('America/Chicago');
foreach ([
    'before the window: today' => ['2026-12-24 01:00', '', '2026-12-24 03:00'],
    'in the window, not run yet: today' => ['2026-12-24 03:20', '2026-12-23T09:30:00Z', '2026-12-24 03:00'],
    'in the window, already run: tomorrow' => ['2026-12-24 03:50', '2026-12-24T09:30:00Z', '2026-12-25 03:00'],
    'after the window: tomorrow' => ['2026-12-24 04:00', '', '2026-12-25 03:00'],
    'over a clock change: still 03:00' => ['2027-03-13 12:00', '', '2027-03-14 03:00'],
] as $label => [$now, $started, $want]) {
    $now = (new \DateTimeImmutable($now, $zone))->setTimezone(new \DateTimeZone('UTC'));
    $got = UpdateStatus::nextWindow($now, $zone, $started);
    $t->check(
        "next window $label (got {$got->format('Y-m-d H:i')})",
        $want === $got->format('Y-m-d H:i') && 'America/Chicago' === $got->getTimezone()->getName()
    );
}

$t->check('no file raised a warning' . ($warnings ? ': ' . $warnings[0] : ''), !$warnings);
$t->finish();
