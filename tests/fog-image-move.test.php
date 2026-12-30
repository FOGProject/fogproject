<?php
/**
 * bin/fog-image-move.php, the program that copies an image on its storage node
 * (#3128, ADR 0072), through a real sshd and the real FOGSSH.
 *
 * It checks that:
 *  - the copy goes on when the session ends and when the main side is killed;
 *  - a second start does nothing, and a dead copy never looks alive;
 *  - no name of a file changes a command;
 *  - it writes and deletes only in the private folder of its job;
 *  - a result is there in full or not at all, and a bad one is refused.
 *
 * Usage: php tests/fog-image-move.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('imagemove');
FogTestHarness::fakeDb()->pdo->rowCount = 0;
\FOG\Service\NodeWrites::useForTest(null, false);
require __DIR__ . '/lib/image-move-sshd.php';

use FOG\Util\ImageMoveFiles;

[$work, $port, $user] = moveSshdStart('fog-image-move');
$t = new FogChecks();
$connect = static function () use ($port, $user): MoveSshdSsh {
    return moveSshdSession($user, $port);
};
$ssh = $connect();
$files = static function (MoveSshdSsh $ssh): ImageMoveFiles {
    return new ImageMoveFiles($ssh, static function (): void {
    });
};
$job = static function (string $token) use ($work): string {
    return "$work/home/.fog-image-move/$token";
};
$run = 0;
/** Two pools and the plan of a job: [token, image folder, copy, pool of the copy]. */
$plan = static function (string $name = 'img', array $manifest = [], array $change = []) use ($work, &$run, &$ssh, $files): array {
    $pools = "$work/pools" . ++$run;
    $from = "$pools/a/$name";
    $token = bin2hex(random_bytes(16));
    $moves = "$pools/b/.chunks/fog-one-1/move";
    mkdir("$from/sub/empty", 0755, true);
    mkdir($moves, 0755, true);
    file_put_contents("$from/d1p1.img", str_repeat('0123456789abcdef', 150000));
    file_put_contents("$from/sub/$name", 'x');
    touch("$from/sub/$name", 1600000000);
    chmod("$from/sub/$name", 0640);
    $files($ssh)->putJob($token, $change + [
        'token' => $token, 'from' => base64_encode($from), 'to' => base64_encode("$moves/$token-new"), 'manifest' => $manifest
    ]);
    return [$token, $from, "$moves/$token-new", "$pools/b"];
};
/** No escapeshellarg(): it drops bytes that are not UTF-8. */
$same = static function (string $one, string $other): bool {
    $null = ['file', '/dev/null', 'r+'];
    $diff = proc_open(['diff', '-r', '--no-dereference', '--', $one, $other], [$null, $null, $null], $pipes);
    return is_resource($diff) && 0 === proc_close($diff);
};
$result = static function (string $token) use (&$ssh, $files): ?array {
    return $files($ssh)->result($token);
};
$ends = static function (string $token) use ($job): bool {
    return moveUntil(static function () use ($job, $token): bool {
        return is_file($job($token) . '/result.json');
    });
};
$do = static function (string $token) use (&$ssh, $ends, $result, $job): string {
    // Or the result of an earlier start would be the answer.
    @unlink($job($token) . '/result.json');
    $ssh->startMove($token);
    $ends($token);
    return implode(' ', (array)$result($token));
};
$hold = static function (bool $isOn) use ($work): void {
    @unlink("$work/child");
    $isOn ? touch("$work/hold") : @unlink("$work/hold");
};
$child = static function () use ($work): int {
    moveUntil(static function () use ($work): bool {
        return '' !== trim((string)@file_get_contents("$work/child"));
    });
    return (int)@file_get_contents("$work/child");
};
$isAlive = static function (int $pid): bool {
    $stat = (string)@file_get_contents("/proc/$pid/stat");
    return '' !== $stat && 1 !== preg_match('/\) [ZX] /', $stat);
};
$parent = static function (int $pid): int {
    return 1 === preg_match('/\) \w (\d+)/', (string)@file_get_contents("/proc/$pid/stat"), $match) ? (int)$match[1] : 0;
};

// ==== The program answers, and a whole copy.
$t->check('the program is found through fog.conf, in a folder with a space and a quote', $ssh->hasMoveProgram());
rename("$work/fog.conf", "$work/fog.conf.off");
$t->check('with no fog.conf there is no program, and no answer', !$ssh->hasMoveProgram() && null === $ssh->moveStatus(str_repeat('a', 32)));
rename("$work/fog.conf.off", "$work/fog.conf");
$t->check('a job that is not there is none', 'none' === $ssh->moveStatus(str_repeat('a', 32)));
$t->check('a token with another text is no command', null === $ssh->moveStatus("a; touch $work/bad") && !file_exists("$work/bad"));
[$token, $from, $to] = $plan();
$t->check('a job folder is private', 0700 === (fileperms($job($token)) & 0777) && 0700 === (fileperms(dirname($job($token))) & 0777));
$t->check('a plan with a free lock is stopped', 'stopped' === $ssh->moveStatus($token) && null === $result($token));
$before = $files($ssh)->listing($from);
$t->check('a whole copy: ' . ($said = $do($token)), 'copied none ' === $said && $same($from, $to));
$t->check('the copy has the times, the sizes and the modes', $before === $files($ssh)->listing($to) && 0640 === (fileperms("$to/sub/img") & 0777));
$t->check('the source did not change', $before === $files($ssh)->listing($from));
$t->check('after the end the lock is free', moveUntil(static function () use (&$ssh, $token): bool {
    return 'stopped' === $ssh->moveStatus($token);
}));
file_put_contents("$to/left", 'from an earlier start');
$t->check('a new start removes what the last one left', 'copied none ' === $do($token) && moveUntil(static function () use ($same, $from, $to): bool {
    return $same($from, $to);
}));
// A start that comes late: the main server can have renamed the copy already.
rename($to, "$to.renamed");
$ssh->startMove($token);
usleep(500000);
$t->check('a start after the result changes nothing', moveUntil(static function () use (&$ssh, $token): bool {
    return 'stopped' === $ssh->moveStatus($token);
}) && 'copied none ' === implode(' ', $result($token) ?? []) && !file_exists($to) && $same($from, "$to.renamed"));
[$token, $from, $to] = $plan();
rmdir(dirname($to));
$t->check('the end of another move removed the folder above the copy', 'copied none ' === $do($token) && $same($from, $to));

// ==== The manifest word.
$rows = static function (string $from): array {
    return [
        [base64_encode('d1p1.img'), 2400000, hash_file('sha256', "$from/d1p1.img")],
        [base64_encode('sub/img'), 1, strtoupper(hash('sha256', 'x'))]
    ];
};
[, $from] = $plan();
$good = $rows($from);
foreach ([
    'full' => $good,
    'extra' => [$good[0]],
    'mismatch' => [$good[0], [$good[1][0], 1, hash('sha256', 'y')]],
    'mismatch ' => array_merge($good, [[base64_encode('gone'), 1, 'x']]),
    'none' => []
] as $word => $manifest) {
    [$token] = $plan('img', $manifest);
    $t->check("the manifest word $word: " . ($said = $do($token)), 'copied ' . trim($word) . ' ' === $said);
}

// ==== The session ends, a second start, the main side is killed.
$hold(true);
[$token, $from, $to] = $plan();
$ssh->startMove($token);
$pid = $child();
// The hold file keeps the copy open, so an answer now is one before its end.
$t->check('a start answers before the copy ends', $isAlive($pid) && null === $result($token));
$ssh->disconnect();
$ssh = $connect();
usleep(300000);
$t->check('the copy goes on after the session ends, and a new session sees it', $isAlive($pid) && 'running' === $ssh->moveStatus($token)
    && null === $result($token));
for ($i = 0; $i < 10; ++$i) {
    $ssh->startMove($token);
}
usleep(300000);
$t->check('ten more starts change nothing', $pid === $child() && $isAlive($pid) && 'running' === $ssh->moveStatus($token));
$hold(false);
$t->check('...and it ends right', $ends($token) && 'copied none ' === implode(' ', $result($token)) && $same($from, $to));

$hold(true);
[$token, $from, $to] = $plan();
$main = pcntl_fork();
if (0 === $main) {
    // A process with a session of its own, which stays open.
    $own = $connect();
    $own->startMove($token);
    sleep(60);
    exit(0);
}
$pid = $child();
posix_kill($main, SIGKILL);
pcntl_waitpid($main, $status);
usleep(300000);
$t->check('the copy goes on after kill -9 of the main side', $isAlive($pid) && 'running' === $ssh->moveStatus($token));
$hold(false);
$t->check('...and it ends right', $ends($token) && $same($from, $to));

// ==== kill -9 of the copy: the lock is free, also with a child that lives on.
$hold(true);
[$token, $from, $to] = $plan();
$ssh->startMove($token);
$pid = $child();
posix_kill($parent($pid), SIGKILL);
$t->check('a dead copy with a child that lives frees the lock, and has no result', moveUntil(static function () use (&$ssh, $token): bool {
    return 'stopped' === $ssh->moveStatus($token);
}, 5) && $isAlive($pid) && null === $result($token));
$hold(false);
$t->check('a new start makes the whole copy', 'copied none ' === $do($token) && $same($from, $to));

// ==== stop
$hold(true);
[$token, $from, $to] = $plan();
$ssh->startMove($token);
$pid = $child();
$ssh->stopMove($token);
$t->check('a stop ends the copy and its child', $ends($token) && !$isAlive($pid) && 'failed none stopped' === implode(' ', $result($token)));
$t->check('...and only the copy is gone', !file_exists($to) && is_dir(dirname($to)) && is_file("$from/d1p1.img"));
$hold(false);
[$token, $from, $to] = $plan();
touch($job($token) . '/stop');
$t->check('a stop before the first block', 'failed none stopped' === $do($token) && !file_exists($to));

// ==== Hard names.
$hard = " a 'b' \"c\" \$HOME `touch $user` ;x\nline \xc3\xa9\xe2\x82\xac \\ -n *";
foreach (['space, quotes, $, `, ;, a new line, \\ and *' => $hard, 'bytes that are not UTF-8' => "r\xe9\xff", 'a dash' => '-rf'] as $what => $name) {
    [$token, $from, $to] = $plan(str_replace('/', '', $name));
    $t->check("a name with $what: " . ($said = $do($token)), 'copied none ' === $said && $same($from, $to));
}

// ==== A folder that the commands of the main server name, with the C locale.
$locale = (string)setlocale(LC_ALL, '0');
setlocale(LC_ALL, 'C');
$odd = "$work/W\xc3\xafn 'x' \$HOME";
mkdir("$odd/in", 0755, true);
$isSynced = true;
try {
    $ssh->syncCurrentMove($odd, "$odd/in");
} catch (\RuntimeException $error) {
    $isSynced = false;
}
$t->check('sync and stat get the right folder with a quote and an umlaut', $isSynced && $ssh->currentMoveFilesystem($odd, "$odd/in"));
$t->check('/proc is another filesystem', !$ssh->currentMoveFilesystem($odd, '/proc'));
$isThrown = 0;
foreach ([static function () use (&$ssh, $odd): void {
    $ssh->syncCurrentMove("$odd/none");
}, static function () use (&$ssh, $odd): void {
    $ssh->currentMoveFilesystem($odd, "$odd/none");
}] as $call) {
    try {
        $call();
    } catch (\RuntimeException $error) {
        ++$isThrown;
    }
}
$t->check('a folder that is not there is no answer', 2 === $isThrown);
$t->check('a folder is the same as itself, and not as one beside it', $ssh->isSameFolder($odd, "$odd/in/..") && !$ssh->isSameFolder($odd, "$odd/in"));
/** '' when the write to the disk works, else the text. */
$writes = static function (string $folder) use (&$ssh): string {
    try {
        $ssh->assertCurrentMoveWrites($folder);
        return '';
    } catch (\RuntimeException $error) {
        return $error->getMessage();
    }
};
$t->check('a write to the disk leaves no folder', '' === $writes("$odd/in/probe") && !file_exists("$odd/in/probe"));
mkdir("$odd/in/probe");
$t->check('...also with a folder from a try that was cut off', '' === $writes("$odd/in/probe") && !file_exists("$odd/in/probe"));
file_put_contents("$odd/file", '');
$t->check('a write that fails is an error', '' !== $writes("$odd/file/probe"));
setlocale(LC_ALL, $locale);

// ==== An account whose .bashrc prints.
file_put_contents("$work/home/.bashrc", "echo -e 'You use\\nfog-image-move 1 none x'\nprintf 'no line end'\necho err >&2\n");
$ssh = $connect();
$hold(true);
[$token, $from, $to] = $plan();
$ssh->startMove($token);
$child();
$t->check('a .bashrc that prints: running is seen', 'running' === $ssh->moveStatus($token) && $ssh->hasMoveProgram());
$hold(false);
$t->check('...and the copy is right', $ends($token) && $same($from, $to) && $ssh->currentMoveFilesystem($from, $from));
$ssh->syncCurrentMove($from);
unlink("$work/home/.bashrc");
$ssh = $connect();

// ==== What stops a copy.
[$token, $from, $to] = $plan();
symlink('/etc/hostname', "$from/link");
$t->check('a link in the image', 'failed none type' === $do($token) && !file_exists($to));
[$token, $from, $to] = $plan();
posix_mkfifo("$from/pipe", 0600);
$t->check('a pipe in the image', 'failed none type' === $do($token) && !file_exists($to));
if (0 !== posix_geteuid()) {
    [$token, $from, $to] = $plan();
    chmod("$from/d1p1.img", 0);
    $t->check('a file that nobody can read', 'failed none read' === $do($token) && !file_exists($to));
}
file_put_contents("$work/bin/dd", "#!/bin/sh\nprintf y | /usr/bin/dd of=\"\${1#if=}\" conv=notrunc 2>/dev/null\n");
chmod("$work/bin/dd", 0755);
[$token, $from, $to] = $plan();
$t->check('a copy that is not the same on the disk', 'failed none compare' === $do($token) && !file_exists($to) && is_file("$from/d1p1.img"));
if (0 !== posix_geteuid()) {
    // dd runs between the copy and the read of it.
    file_put_contents("$work/bin/dd", "#!/bin/sh\nchmod 0 \"\${1#if=}\"\n");
    [$token, $from, $to] = $plan();
    $t->check('a copy that cannot be read again is not a fault of the old disk: ' . ($said = $do($token)), 'failed none reread' === $said
        && !file_exists($to) && is_file("$from/d1p1.img"));
}
unlink("$work/bin/dd");

// ==== Each target but the private folder of the token is refused, and stays.
[, , , $pool] = $plan();
$zeros = str_repeat('0', 32);
foreach ([
    'an image path' => "$pool/win11",
    'dev' => "$pool/dev/.fog-move/x",
    'the folder of another token' => "$pool/.chunks/fog-one-1/move/$zeros-new",
    'a path with ..' => "$pool/.chunks/fog-one-1/move/../../../TOKEN-new",
    'an old folder' => "$pool/.chunks/fog-one-1/move/TOKEN-old",
    'a relative path' => 'x/.chunks/fog-one-1/move/TOKEN-new',
    'a server folder that is not there' => "$pool/.chunks/fog-two/move/TOKEN-new"
] as $what => $target) {
    [$token] = $plan();
    $target = str_replace('TOKEN', $token, $target);
    $isMade = '/' === $target[0] && is_dir(dirname($target)) && false === strpos($target, '..');
    if ($isMade || 'an image path' === $what) {
        mkdir($target, 0755, true);
        touch("$target/keep");
    }
    file_put_contents($job($token) . '/plan.json', json_encode([
        'token' => $token, 'from' => base64_encode("$pool/none"), 'to' => base64_encode($target), 'manifest' => []
    ]));
    $t->check("$what is refused as the target", 'failed none plan' === $do($token) && (!is_dir($target) || is_file("$target/keep")));
}
[$token, , $to] = $plan();
rename(dirname($to), "$work/elsewhere");
symlink("$work/elsewhere", dirname($to));
$t->check('a link in place of the move folder is refused', 'failed none plan' === $do($token) && !file_exists("$work/elsewhere/" . basename($to)));
[$token] = $plan('img', [], ['token' => $zeros]);
$t->check('a plan of another token is refused', 'failed none plan' === $do($token));

// ==== The result.
[$token] = $plan();
$do($token);
$text = (string)file_get_contents($job($token) . '/result.json');
$part = 0;
for ($i = 0; $i < 10; ++$i) {
    $ssh->startMove($token);
    for ($at = microtime(true); microtime(true) - $at < 0.4;) {
        $now = @file_get_contents($job($token) . '/result.json');
        $part += false !== $now && $now !== $text ? 1 : 0;
        usleep(2000);
    }
}
$t->check('a reader never sees a part of a result', 0 === $part);
moveUntil(static function () use (&$ssh, $token): bool {
    return 'stopped' === $ssh->moveStatus($token);
});
$good = (array)json_decode($text, true);
foreach ([
    'of another token' => ['token' => $zeros], 'with an unknown state' => ['state' => 'done'], 'with an unknown word' => ['manifest' => "full'"],
    'with an unknown reason' => ['reason' => '<b>'], 'with a list in it' => ['reason' => ['x']], 'above 4096 bytes' => ['more' => str_repeat('x', 4096)]
] as $what => $change) {
    file_put_contents($job($token) . '/result.json', json_encode($change + $good));
    $t->check("a result $what is bad", ['state' => 'bad', 'manifest' => 'none', 'reason' => ''] === $result($token));
}
unlink($job($token) . '/result.json');
symlink('/etc/hostname', $job($token) . '/result.json');
$t->check('a link in place of the result is bad', 'bad' === $result($token)['state']);

// ==== The folders of old jobs.
$hold(true);
[$busy] = $plan();
$ssh->startMove($busy);
$child();
[$idle] = $plan();
[$young] = $plan();
mkdir("$work/home/.fog-image-move/other");
foreach ([$busy, $idle, 'other'] as $name) {
    touch($job($name), time() - 90000);
}
[$token] = $plan();
$ssh->startMove($token);
moveUntil(static function () use ($job, $idle): bool {
    return !is_dir($job($idle));
}, 5);
$t->check('a start removes the old folder of a job with a free lock, and no other', !is_dir($job($idle)) && is_dir($job($busy)) && is_dir($job($young))
    && is_dir($job('other')));
$hold(false);
$ends($busy);
$ends($token);
$files($ssh)->removeJob($token);
$t->check('the main server can remove the folder of a job', !is_dir($job($token)));
$t->finish();
