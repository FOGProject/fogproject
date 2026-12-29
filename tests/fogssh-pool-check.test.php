<?php
/**
 * What FOGSSH asks a storage node about a storage pool, through a real sshd
 * (#4392). The answer must not change when the .bashrc of the storage account
 * prints a text, nor when the path has an umlaut and PHP has the C locale.
 *
 * tests/fogssh-pool-archive-capability.test.php covers the headers themselves.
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
$t->finish();
