<?php
/**
 * What FOGSSH asks a storage node about a storage pool, through a real sshd
 * (#4392). The answer must not change when the .bashrc of the storage account
 * prints a text, nor when the path has an umlaut and PHP has the C locale.
 *
 * tests/fogssh-pool-archive-capability.test.php covers the headers themselves.
 *
 * It uses no database. It names FOG_TEST_DSN because only the CI job with that
 * variable allows `unshare`, which the real mounts need. The other job skips them.
 *
 * Usage: php tests/fogssh-pool-check.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('poolcheck');
FogTestHarness::fakeDb()->pdo->rowCount = 0;
\FOG\Service\NodeWrites::useForTest(null, false);
require __DIR__ . '/lib/image-move-sshd.php';

[$work, $port, $user] = moveSshdStart('pool check');
$t = new FogChecks();
// The test folder is on no disk of its own, and no web server runs here.
file_put_contents("$work/bin/findmnt", "#!/bin/sh\n[ -e \"\$5\" ] && echo ABCD-1234\n");
file_put_contents("$work/bin/curl", "#!/bin/sh\nprintf 'HTTP/1.1 401 x\\r\\nX-FOG-Capture-Pool: 1\\r\\n\\r\\n'\n");
chmod("$work/bin/findmnt", 0755);
chmod("$work/bin/curl", 0755);
mkdir("$work/plain");
mkdir("$work/other");
$odd = "$work/B\xc3\xbcro 'x' \$HOME";
mkdir($odd);
$long = str_repeat('Welcome to this storage node. ', 40);
foreach ([
    'no text at sign-in' => null,
    'a line at sign-in' => "echo Welcome\n",
    'a text with no line end' => "printf Welcome\n",
    'a long text' => "echo '$long'\n"
] as $what => $bashrc) {
    @unlink("$work/home/.bashrc");
    null === $bashrc || file_put_contents("$work/home/.bashrc", $bashrc);
    $ssh = moveSshdSession($user, $port);
    foreach (['a plain path' => "$work/plain", 'a path with an umlaut, a quote and $' => $odd] as $which => $path) {
        $locale = (string)setlocale(LC_ALL, '0');
        setlocale(LC_ALL, 'C');
        $got = [
            $ssh->matchesCapturePool($path, $path, 'abcd-1234'),
            $ssh->matchesCapturePool($path, $path, 'abcd-9999'),
            $ssh->matchesCapturePool($path, "$work/other", 'abcd-1234'),
            $ssh->matchesCapturePool("$path/none", "$path/none", 'abcd-1234')
        ];
        setlocale(LC_ALL, $locale);
        $t->check("$what, $which: the pool, another disk, another folder, no folder: " . json_encode($got), [true, false, false, false] === $got);
    }
    $t->check("$what: the header of the node is seen, and no other one", $ssh->supportsPinnedCapture('fog') && !$ssh->supportsPoolArchive('fog'));
    $ssh->disconnect();
}

// Two mounts on one folder: findmnt has a line for each, the hidden one first.
$ssh = moveSshdSession($user, $port);
foreach (['two disks' => ['AAAA-1111', 'BBBB-2222'], 'a disk below one with no UUID' => ['AAAA-1111', ''], 'a disk above one with no UUID' => ['', 'BBBB-2222'],
    'one disk twice, one with no UUID between' => ['AAAA-1111', '', 'AAAA-1111'], 'one disk twice, another one on top' => ['AAAA-1111', 'AAAA-1111', 'BBBB-2222']
] as $what => $lines) {
    file_put_contents("$work/bin/findmnt", "#!/bin/sh\nprintf '%s\\n' '" . implode("' '", $lines) . "'\n");
    foreach (array_unique($lines) as $uuid) {
        $t->check("$what on one folder: '$uuid' is not the pool", !$ssh->matchesCapturePool("$work/plain", "$work/plain", $uuid));
    }
}
file_put_contents("$work/bin/findmnt", "#!/bin/sh\nprintf 'AAAA-1111\\nAAAA-1111\\n'\n");
$t->check('one disk twice on one folder is that disk, and no other one', $ssh->matchesCapturePool("$work/plain", "$work/plain", 'aaaa-1111')
    && !$ssh->matchesCapturePool("$work/plain", "$work/plain", 'bbbb-2222') && !$ssh->matchesCapturePool("$work/plain", "$work/plain", ''));
file_put_contents("$work/bin/findmnt", "#!/bin/sh\necho\n");
$t->check('one disk with no UUID has the answer of before', $ssh->matchesCapturePool("$work/plain", "$work/plain", '')
    && !$ssh->matchesCapturePool("$work/plain", "$work/plain", 'aaaa-1111'));
// The same with the real findmnt and real mounts, in a namespace of its own.
$real = trim((string)shell_exec('command -v findmnt'));
exec('unshare -rm true 2>&1', $said, $code);
if (0 === $code && '' !== $real) {
    $mounted = static function (string $mounts) use ($work, $real): void {
        file_put_contents("$work/bin/findmnt", "#!/bin/sh\nexec unshare -rm sh -c '$mounts exec $real \"\$@\"' sh \"\$@\"\n");
    };
    $mounted('mount --bind /usr "$5" &&');
    $uuid = trim((string)shell_exec(escapeshellarg("$work/bin/findmnt") . ' -rn -o UUID --target ' . escapeshellarg("$work/plain")));
    $t->check("a real mount is the pool: '$uuid'", $ssh->matchesCapturePool("$work/plain", "$work/plain", $uuid));
    $mounted('mount --bind /usr "$5" && mount --bind "$5" "$5" &&');
    $t->check('...also when the folder is mounted on itself', $ssh->matchesCapturePool("$work/plain", "$work/plain", $uuid));
    $mounted('mount --bind /usr "$5" && mount -t tmpfs none "$5" &&');
    $t->check('...and with a real mount on top of it, it is not', !$ssh->matchesCapturePool("$work/plain", "$work/plain", $uuid)
        && !$ssh->matchesCapturePool("$work/plain", "$work/plain", ''));
} else {
    echo 'SKIP real mounts: no namespace or no findmnt here (', implode(' ', $said), ")\n";
    $t->check('a machine that lets a user make a namespace runs them', '0' !== trim((string)@file_get_contents('/proc/sys/kernel/apparmor_restrict_unprivileged_userns')));
}
$ssh->disconnect();
$t->finish();
