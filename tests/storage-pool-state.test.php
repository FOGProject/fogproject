<?php
/**
 * StoragePools asks a node at most once a minute, and says what the answer
 * means for a pool (#3995).
 *
 * A stub stands in place of ssh (tests/lib/pool-ssh-stub.php). Checks that:
 *  - a second reader uses the kept answer, also while the first one still reads;
 *  - a fresh read always asks, and its answer takes the place of the kept one;
 *  - each read asks for the recorded folders too;
 *  - each state, in its order, and the rules of the node's own folder;
 *  - the export, with and without etab, also for a path with a space;
 *  - each reason has its sentence.
 *
 * Usage: php tests/storage-pool-state.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('storage-pool-state');
require_once __DIR__ . '/lib/pool-ssh-stub.php';

use FOG\Net\PoolReader;
use FOG\Router\MetricsCache;
use FOG\Util\StoragePools;

$t = new FogChecks();
PoolSshStub::install();
$log = PoolSshStub::$dir . '/log';
ini_set('error_log', $log);

// ---- facts() and lastFacts().
$node = PoolSshStub::node();
PoolSshStub::$pools = ['/images', '/data/images/', '/off'];
$echo = 'printf "fog-pool-read 1\n"; i=0; while IFS= read -r p; do i=$((i + 1)); printf "$i\thung\tyes\n"; done <"stdin.$n"; echo end';
PoolSshStub::answer($echo);
$t->check('nothing was read yet', null === StoragePools::lastFacts($node) && 0 === PoolSshStub::starts());
$first = StoragePools::facts($node, ['/images'], false);
$t->check('a read asks for all recorded folders', ['/images', '/data/images', '/off'] === PoolSshStub::lines('stdin.1')
    && ['/images', '/data/images/', '/off'] === array_keys($first['facts']));
$t->check('a second read uses the kept answer', $first === StoragePools::facts($node, ['/off'], false) && 1 === PoolSshStub::starts());
$t->check('lastFacts() gives it too', $first === StoragePools::lastFacts($node) && 1 === PoolSshStub::starts());
StoragePools::facts(PoolSshStub::node(6), [], false);
$t->check('another node has its own answer', 2 === PoolSshStub::starts());
StoragePools::facts($node, ['/images'], true);
$fresh = StoragePools::facts($node, ['/new'], true);
$t->check('a fresh read asks each time', 4 === PoolSshStub::starts());
$t->check('...and has the recorded folders and the new one', ['/images', '/data/images/', '/off', '/new'] === array_keys($fresh['facts']));
$t->check('the next read has the new folder', $fresh === StoragePools::facts($node, ['/new', '/images'], false) && 4 === PoolSshStub::starts());
$more = StoragePools::facts($node, ['/newer'], false);
$t->check('a kept answer without the folder is not used', 5 === PoolSshStub::starts() && isset($more['facts']['/newer'], $more['facts']['/off']));

// 61 seconds later.
$file = MetricsCache::file('pool-facts-5');
$data = json_decode((string)file_get_contents($file), true);
$data['at'] -= 61;
file_put_contents($file, json_encode($data));
$t->check('lastFacts() has no limit of age', $more === StoragePools::lastFacts($node) && 5 === PoolSshStub::starts());
StoragePools::facts($node, [], false);
$t->check('after a minute the node is asked again', 6 === PoolSshStub::starts());

// A failed read is an answer too: the node is not asked again at once.
PoolSshStub::answer('exit 255');
StoragePools::facts($node, [], true);
$bad = StoragePools::facts($node, [], false);
$t->check('a failure is kept', null !== $bad['why'] && 1 === PoolSshStub::starts());
$t->check('the wait is longer than a read', FogTestHarness::getStatic('FOG\\Net\\PoolReader', '_seconds') < StoragePools::WAIT);

/** Two readers at once: the second starts while the ssh of the first runs. */
$twoReaders = static function (array $paths) use ($node): array {
    $pid = pcntl_fork();
    if (0 === $pid) {
        StoragePools::facts($node, $paths, false);
        // Not exit(): the end of the test belongs to the parent.
        posix_kill(getmypid(), SIGKILL);
    }
    for ($i = 0; PoolSshStub::starts() < 1 && $i < 3000; ++$i) {
        usleep(10000);
    }
    $answer = StoragePools::facts($node, $paths, false);
    pcntl_waitpid($pid, $status);
    return $answer;
};
if (function_exists('pcntl_fork')) {
    unlink($file);
    PoolSshStub::answer('sleep 1; ' . $echo);
    $got = $twoReaders(['/images']);
    $t->check('two readers at once start one ssh', 1 === PoolSshStub::starts() && isset($got['facts']['/images']));
    // The kept answer is fresh, but has not the folder that both ask for.
    PoolSshStub::answer('sleep 1; ' . $echo);
    $got = $twoReaders(['/both']);
    $t->check('...also for a folder that the kept answer lacks', 1 === PoolSshStub::starts() && isset($got['facts']['/both']));
}
if (0 !== posix_geteuid()) {
    chmod(FOG_CACHE_DIR, 0500);
    PoolSshStub::answer($echo);
    $got = StoragePools::facts(PoolSshStub::node(7), ['/new'], false);
    chmod(FOG_CACHE_DIR, 0700);
    $t->check('a cache folder that cannot be written: it still reads', isset($got['facts']['/new'], $got['facts']['/off']));
}
$kept = (string)shell_exec('cat ' . escapeshellarg(FOG_CACHE_DIR) . '/* ' . escapeshellarg($log));
$t->check('no key and no password in a kept file or in the log', '' !== $kept && false === strpos($kept, 'CANARY'));

// ---- state().
/** The state of one folder, from the text of the script to the key. */
$state = static function (array $change = [], array $pool = [], string $path = '/data/images') use ($node): array {
    PoolSshStub::says(PoolSshStub::whole(PoolSshStub::folder(1, $path, $change)));
    $pool += ['path' => $path, 'own' => false, 'filesystemUUID' => 'abcd-1234', 'enabled' => true, 'minFree' => 0];
    return StoragePools::state($pool, PoolReader::read($node, [$pool['path']]));
};
$is = static function (string $label, array $want, array $got) use ($t): void {
    $part = array_intersect_key($got, $want);
    ksort($want);
    ksort($part);
    $t->check($label . ': ' . json_encode($got), $want === $part);
};
$noTotals = ['total' => null, 'used' => null, 'free' => null];
$root = ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"'];

$got = $state();
$t->check('a good pool: ' . json_encode($got), [
    'key' => 'ready', 'why' => null, 'problem' => null, 'detail' => null, 'at' => $got['at'], 'total' => 1000, 'used' => 300, 'free' => 700, 'exported' => true
] === $got && is_int($got['at']));
$is('a UUID in capital letters is equal', ['key' => 'ready'], $state([], ['filesystemUUID' => 'ABCD-1234']));
$is('...also the one of the node', ['key' => 'ready'], $state(['mount' => 'UUID="ABCD-1234" TARGET="/data" FSTYPE="vfat"']));
$is('a stored path with a slash', ['key' => 'ready', 'exported' => true], $state([], ['path' => '/data/images/']));
$is('an unmounted disk: the disk of / answers', ['key' => 'notmounted', 'why' => null, 'exported' => null] + $noTotals, $state($root));
$is('no folder', ['key' => 'notmounted'] + $noTotals, $state([
    'realpath' => '', 'mount' => '', 'size' => '', 'owned' => 'no', 'writable' => 'no', 'dev' => 'no', 'marks' => 'no', 'etab' => ''
]));
$is('a pool that is off', ['key' => 'disabled', 'why' => null], $state($root, ['enabled' => false]));
$is('a folder with no UUID', ['key' => 'unknown', 'why' => 'nouuid'] + $noTotals, $state(['mount' => 'UUID="" TARGET="/data" FSTYPE="zfs"']));
$is('a link', ['key' => 'notready', 'problem' => 'link', 'free' => 700], $state(['realpath' => '/else', 'owned' => 'no']));
$is('no recorded UUID', ['key' => 'notready', 'problem' => 'uuid'], $state(['owned' => 'no'], ['filesystemUUID' => null]));
$is('another owner', ['key' => 'notready', 'problem' => 'owner'], $state(['owned' => 'no', 'writable' => 'no']));
$is('no write access', ['key' => 'notready', 'problem' => 'writable'], $state(['writable' => 'no', 'dev' => 'no']));
$is('no good dev', ['key' => 'notready', 'problem' => 'dev'], $state(['dev' => 'no', 'etab' => '']));
$is('no export', ['key' => 'notexported', 'problem' => null, 'exported' => false], $state(['etab' => ''], ['minFree' => 9999]));
$is('the export of dev is missing', ['key' => 'notexported', 'exported' => false], $state(['etab' => '/data/images *(ro,fsid=2)']));
$is('a mark is missing', ['key' => 'notexported', 'exported' => true], $state(['marks' => 'no']));
$is('less than the minimum', ['key' => 'belowminimum', 'free' => 700], $state([], ['minFree' => 701]));
$is('exactly the minimum', ['key' => 'ready'], $state([], ['minFree' => '700']));

// With no readable etab, both lists must have the pair.
$enc = '/my\\040pool';
$config = ["$enc *(ro,fsid=2)", "$enc/dev *(rw,fsid=3)"];
$mountd = ["$enc *", "$enc/dev *"];
$is('a path with a space', ['key' => 'ready', 'exported' => true], $state([], [], '/my pool'));
foreach ([[$config, $mountd, true], [$config, '', false], ['', $mountd, false], ['', '', false], [$config, ["$enc *"], false]] as list($a, $b, $want)) {
    $is(
        'no etab, a path with a space, ' . json_encode([$a, $b]),
        ['key' => $want ? 'ready' : 'notexported', 'exported' => $want],
        $state(['etab' => 'unreadable', 'poolexports' => $a, 'showmount' => $b], [], '/my pool')
    );
}

// The node's own folder.
$own = ['path' => '/images', 'own' => true, 'filesystemUUID' => null];
$bare = ['etab' => '', 'marks' => 'no'];
$is('/images with no UUID, export and marks', ['key' => 'ready', 'exported' => null, 'free' => 700], $state($root + $bare, $own, '/images'));
$is('...on ZFS', ['key' => 'ready', 'why' => null], $state(['mount' => 'UUID="" TARGET="/" FSTYPE="zfs"'] + $bare, $own, '/images'));
$is('...as a link', ['key' => 'ready'], $state(['realpath' => '/srv/images'] + $bare, $own, '/images'));
$is('...with a recorded UUID and another disk', ['key' => 'notmounted'] + $noTotals, $state($root + $bare, ['filesystemUUID' => 'abcd-1234'] + $own, '/images'));
$is('...with a recorded UUID and none to read', ['key' => 'unknown', 'why' => 'nouuid'], $state(['mount' => ''] + $bare, ['filesystemUUID' => 'abcd-1234'] + $own, '/images'));
$is('...of another owner', ['key' => 'notready', 'problem' => 'owner'], $state(['owned' => 'no'] + $bare, $own, '/images'));
$is('...below the minimum', ['key' => 'belowminimum'], $state($bare, ['minFree' => 701] + $own, '/images'));
$is('...that is gone', ['key' => 'notmounted'], $state(['realpath' => ''] + $bare, $own, '/images'));

// No facts.
$pool = ['path' => '/data/images', 'own' => false, 'filesystemUUID' => 'abcd-1234', 'enabled' => true, 'minFree' => 0];
$nothing = ['key' => 'unknown', 'why' => null, 'problem' => null, 'detail' => null, 'at' => null] + $noTotals + ['exported' => null];
$is('not read yet', $nothing, StoragePools::state($pool, null));
$is('not read yet, and off', ['key' => 'disabled'] + $nothing, StoragePools::state(['enabled' => false] + $pool, null));
$is('a folder with a bad line', ['key' => 'unknown', 'why' => 'badanswer'] + $noTotals, $state(['size' => null]));
PoolSshStub::says(PoolSshStub::whole(''));
$is('a folder that hangs', ['key' => 'unknown', 'why' => 'hung'] + $noTotals, StoragePools::state($pool, PoolReader::read($node, ['/data/images'])));
PoolSshStub::answer('exit 7');
$answer = PoolReader::read($node, ['/data/images']);
$is('a node with no answer', ['key' => 'unknown', 'why' => 'badanswer', 'at' => $answer['at']], StoragePools::state($pool, $answer));
PoolSshStub::$hostKeys = null;
$is('a node whose installer has not run', ['key' => 'unknown', 'why' => 'nohostkey'], StoragePools::state($pool, PoolReader::read($node, ['/data/images'])));

// ---- the sentences.
$texts = array_map([StoragePools::class, 'whyText'], [
    'nokey', 'address', 'hung', 'nouuid', 'nohostkey', 'hostkey', 'refused', 'unreachable', 'badanswer'
]);
$t->check('each reason has its own sentence', 9 === count(array_unique(array_filter($texts))));
$t->check('an unknown reason has none', '' === StoragePools::whyText('x'));
$t->finish();
