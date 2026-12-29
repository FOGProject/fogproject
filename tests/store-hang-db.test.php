<?php
/**
 * A storage node that hangs, in the checks of the image store IDs (#4177).
 *
 * THE RISK. The service that deletes files asks each node. A network mount
 * whose server is off never answers, and then the service stops for ever, or it
 * leaves one more process on the node in each run. And a node that is healthy
 * must not be taken for one that hangs: then no delete ends. A person who saves a
 * storage node, or opens its page, must not wait for ever either.
 *
 * The real StoreIdPass, FileDeleter and FOGSSH run against a real database and
 * a real sshd (tests/lib/store-pass-rig.php). A node hangs in three ways: its
 * sessions stop (storeSshdHang()), its sshd takes no new session
 * (storeSshdFreeze()), or a stat of a folder never ends (storeSshdDead()), for
 * an ext-ssh2 that cannot limit a call.
 *
 * FOG_TEST_SERIAL: it asserts how long a call to a node that hangs takes.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), ext-ssh2 and sshd. A
 * run without them prints SKIP, but no sshd or ext-ssh2 fails in CI. Its
 * scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-hang-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store hang DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Base\FOGBase;
use FOG\Exception\StoreUnread;
use FOG\Items\User;
use FOG\Net\FOGSSH;
use FOG\Service\FileDeleter;
use FOG\Util\StoreClash;
use FOG\Util\StoreId;
use FOG\Util\StoreNodes;
use FOG\Util\StoreStates;
use FOG\Util\StoreUser;

[
    'pdo' => $pdo, 'work' => $work, 'port' => $port, 'user' => $user, 't' => $t, 'closed' => $closed, 'disk' => $disk, 'mark' => $mark, 'text' => $text,
    'copied' => $copied, 'addNode' => $addNode, 'addPool' => $addPool, 'addImage' => $addImage, 'setNode' => $setNode, 'reset' => $reset,
    'records' => $records, 'record' => $record, 'pass' => $pass, 'service' => $service, 'logged' => $logged,
    'delete' => $delete, 'image' => $image
] = require __DIR__ . '/lib/store-pass-rig.php';

$node = (object)['user' => $user, 'pass' => 'unused', 'ip' => '127.0.0.1', 'sshport' => $port];
$dir = "$work/hang";
mkdir("$dir/sub", 0700, true);
touch("$dir/.mntcheck");
file_put_contents("$dir/.fog-store-id", OLD);
mkdir("$work/real");
touch("$work/real/.mntcheck");
file_put_contents("$work/real/.fog-store-id", OTHER);
for ($i = 0; $i < 200; $i++) {
    touch("$dir/sub/$i");
}
$canLimit = function_exists('ssh2_set_timeout');
if (!$canLimit) {
    echo "NOTE: this ext-ssh2 has no ssh2_set_timeout() (1.5.0), so only a dead mount is tested\n";
}

// ---- one call ---------------------------------------------------------------------------------------------------------
$t->check('a disk that spins up is no hang: the limit is 60 s', 60 === (new \ReflectionClass(StoreId::class))->getConstant('LIMIT'));
// The shortest one: FOGSSH::within() takes a call that is one second below the
// limit for one that reached it, so with 1 each call would hang.
StoreIdSsh::$limit = 2;
$slow = StoreId::connect($node);
$t->check('the late answer of a call that reached the limit is not used', 'failed' === $slow->within(static function (): string {
    sleep(2);
    return 'late';
}, 'failed') && $slow->isStuck());
$slow->disconnect();
foreach ($canLimit ? [
    'lstat' => static function (FOGSSH $on) use ($dir) {
        return @$on->sftp_lstat("$dir/.fog-store-id");
    },
    'readRange' => static function (FOGSSH $on) use ($dir) {
        try {
            return $on->readRange("$dir/.fog-store-id", 0, 32);
        } catch (\RuntimeException $e) {
            return false;
        }
    },
    'opendir' => static function (FOGSSH $on) use ($dir) {
        return $on->listDir("$dir/sub") ?? false;
    },
    'fopen of the stream wrapper' => static function (FOGSSH $on) use ($dir) {
        return $on->within(static function () use ($on, $dir) {
            return @fopen($on->sftpUrl("$dir/new"), 'x');
        }, false);
    },
    'unlink' => static function (FOGSSH $on) use ($dir) {
        return $on->unlinkFile("$dir/sub/0");
    },
] : [] as $label => $call) {
    $slow = StoreId::connect($node);
    // The SFTP part is open.
    $slow->sftp_lstat($dir);
    $hung = storeSshdHang();
    $since = microtime(true);
    $answer = $call($slow);
    $took = microtime(true) - $since;
    $live = StoreId::look($slow, $dir);
    $isGone = $slow->isGone("$dir/.fog-store-id");
    $all = microtime(true) - $since;
    storeSshdWake($hung);
    $t->check(sprintf('%s of a node that hangs ends (%.1f s, and %.1f s with two more questions)', $label, $took, $all), $took < 20 && $all < $took + 3);
    $t->check("$label: nobody can tell, and nothing is gone", false === $answer && null === $live && false === $isGone && $slow->isStuck());
    // The late answer must not become that of another call.
    usleep(200000);
    $t->check("$label: the node is back, and the session stays closed", null === StoreId::look($slow, "$dir/sub")
        && false === $slow->isGone("$dir/nofile") && false === @$slow->sftp_lstat($dir));
    $slow->disconnect();
}
// The shared session deletes and copies, and one call of it can take long.
$shared = new StoreIdSsh();
$shared->__set('host', $node->ip);
$shared->connect('', $port);
$shared->sftp_lstat($dir);
storeSshdHang(3);
$since = microtime(true);
$stat = @$shared->sftp_lstat("$dir/.fog-store-id");
$t->check('the shared session waits for a node that is slow, and gets the answer', 32 === ($stat['size'] ?? 0) && microtime(true) - $since > 2);
$stream = $shared->exec('sleep 3; echo done');
stream_set_blocking($stream, true);
$t->check('and for a command that says nothing for a time', "done\n" === stream_get_contents($stream));

// ---- a dead mount, and an ext-ssh2 that cannot limit a call ---------------------------------------------------------
StoreIdSsh::$isOld = true;
foreach (['no forced command' => $port] + StoreIdSsh::$ports as $label => $at) {
    $old = StoreId::connect((object)(['sshport' => $at] + (array)$node));
    // The second one gives an error.
    $old->checkAnswers($dir);
    $old->checkAnswers("$dir/nofolder");
    $t->check("a healthy account, $label: it does not hang", !$old->isStuck());
    if ('reads its input' !== $label) {
        $t->check("a healthy account, $label: SFTP works after it", OLD === StoreId::look($old, $dir)
            && StoreId::NO_STORE === StoreId::look($old, "$dir/sub") && in_array('10', $old->listDir("$dir/sub") ?? [], true)
            && $old->unlinkFile("$dir/sub/10") && touch("$dir/sub/10"));
    }
    $old->disconnect();
}
storeSshdDead($dir);
$old = StoreId::connect($node);
$old->checkAnswers("$work/real");
$t->check('a folder beside the dead one', [] === storeSshdHung() && !$old->isStuck() && OTHER === StoreId::look($old, "$work/real"));
$old->disconnect();
$old = StoreId::connect($node);
// The SFTP part is open.
$old->sftp_lstat($work);
$since = microtime(true);
$old->checkAnswers($dir);
$took = microtime(true) - $since;
$t->check(sprintf('a dead folder: the question ends (%.1f s)', $took), $old->isStuck() && $took >= 2 && $took < 15 && 1 === count(storeSshdHung()));
$since = microtime(true);
$t->check('a dead folder: nobody can tell, and nothing is gone', null === StoreId::look($old, $dir) && false === $old->isGone("$dir/nofile")
    && null === StoreId::look($old, "$work/real"));
$old->checkAnswers($dir);
$old->disconnect();
$took = microtime(true) - $since;
$pid = storeSshdHung()[0] ?? 0;
$t->check(sprintf('a dead folder: the session closes at once (%.1f s)', $took), $took < 1.5 && 1 === count(storeSshdHung()) && posix_kill($pid, 0));
// PHP ends with the session open.
$since = microtime(true);
exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/lib/store-hang-child.php') . ' ' . escapeshellarg($work) . " $port " . escapeshellarg($dir) . ' 2>&1', $said, $status);
$took = microtime(true) - $since;
$t->check(sprintf('a dead folder: PHP ends too (%.1f s): %s', $took, implode(' ', $said)), 0 === $status && 'stuck' === end($said) && $took < 20
    && 2 === count(storeSshdHung()));
storeSshdNoTimeout(true);
$old = StoreId::connect($node);
$old->checkAnswers($dir);
$t->check('a node with no timeout command is asked too', $old->isStuck() && 3 === count(storeSshdHung()));
$old->disconnect();
$old = StoreId::connect($node);
$old->checkAnswers("$work/real");
$t->check('and a living folder there answers', !$old->isStuck() && OTHER === StoreId::look($old, "$work/real"));
$old->disconnect();
storeSshdNoTimeout(false);
// The shared session has no limit, so it asks nothing.
$shared->checkAnswers($dir);
$t->check('the shared session asks nothing', !$shared->isStuck() && 3 === count(storeSshdHung()));
for ($i = 0; $i < 100 && posix_kill($pid, 0); $i++) {
    usleep(100000);
}
$t->check('a dead folder: the first command on the node is over', !posix_kill($pid, 0));

/** How many stats hang since the last call. */
$asks = static function (): int {
    static $old = 0;
    $now = count(storeSshdHung());
    $new = $now - $old;
    $old = $now;
    return $new;
};
/** The sign-ins to a node since $reset(). */
$signs = static function (int $nodeID): int {
    return count(array_intersect(StoreIdSsh::$signIns, ["10.9.0.$nodeID"]));
};
/** Makes each hang older than the wait before the next question. */
$later = static function (): void {
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', array_map(static function (array $folders): array {
        return array_map(static function (int $at): int {
            return $at - 601 * 1000000000;
        }, $folders);
    }, FogTestHarness::getStatic(StoreNodes::class, '_hangs')));
};
/** Stops the sessions once, when SFTP opens a file in a folder. */
$stopIn = static function (string $folder) use ($disk): \ArrayObject {
    $hung = new \ArrayObject();
    $hook = static function (string $path) use (&$hook, $hung, $disk, $folder): void {
        if (0 === strpos($path, "$disk/$folder/")) {
            $hung->exchangeArray(storeSshdHang());
            return;
        }
        StoreIdSsh::$before = $hook;
    };
    StoreIdSsh::$before = $hook;
    return $hung;
};

// ---- a node whose sessions stop ----------------------------------------------------------------------------------------
StoreIdSsh::$isOld = false;
storeSshdDead();
$asks();
if ($canLimit) {
    $reset();
    $record(1, 'nas', OLD);
    $mark('nas', OLD);
    $hung = $stopIn('nas');
    $since = microtime(true);
    $said = $service();
    $took = microtime(true) - $since;
    storeSshdWake($hung->getArrayCopy());
    $t->check(sprintf('a node hangs: the pass ends, and the queue runs (%.1f s)', $took), 0 < count($hung)
        && $took < 20 && false !== strpos($said, 'to delete found'));
    $service();
    $t->check('a node hangs: FOG keeps the record, and asks for the folder once in two passes', OLD === $records()['1 nas']
        && 1 === $signs(1) && 1 === $logged("$disk/nas on the storage node node1"));
    $t->check('a node hangs: the other nodes get an ID', $text('nas/images') === ($records()['2 mount/images'] ?? '')
        && $text('apart') === ($records()['3 apart'] ?? ''));
    // A pool of node 1.
    $reset();
    $mark('pool', null);
    $addPool(1, 'pool');
    $pass();
    $hung = $stopIn('pool');
    $service();
    storeSshdWake($hung->getArrayCopy());
    $t->check('a pool hangs: the log names it, and not the other folder', 0 < count($hung)
        && 1 === $logged("$disk/pool on the storage node node1") && 0 === $logged("$disk/nas on"));
    mkdir("$disk/nas/mine");
    $out = $delete(1, 'mine');
    $t->check('a pool hangs: a delete in the other folder of the node works: ' . json_encode($out), FileDeleter::DELETED === $out['result'] && !is_dir("$disk/nas/mine"));
    // A delete on node 1 asks node 2, which hangs.
    $reset();
    $image();
    $pass();
    $hung = $stopIn('mount/images');
    $since = microtime(true);
    $out = $delete(1, 'images/win');
    $took = microtime(true) - $since;
    storeSshdWake($hung->getArrayCopy());
    $t->check(sprintf('a delete asks a node that hangs: the files stay, and it ends (%.1f s): %s', $took, json_encode($out)), 0 < count($hung) && $took < 20
        && FileDeleter::DELETED !== $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));
}

// ---- a node with a dead mount, and an ext-ssh2 that cannot limit a call ---------------------------------------------
StoreIdSsh::$isOld = true;
$reset();
$record(1, 'nas', OLD);
$mark('nas', OLD);
$looked = [];
StoreIdSsh::$onStat = static function (string $path) use (&$looked): void {
    $looked[] = $path;
};
storeSshdDead("$disk/nas");
$since = microtime(true);
$said = $service();
$took = microtime(true) - $since;
$t->check(sprintf('a dead mount: the pass ends, and the queue runs (%.1f s)', $took), $took < 20 && false !== strpos($said, 'to delete found'));
$t->check('a dead mount: SFTP asks for nothing on it', [] !== $looked && [] === preg_grep('~^' . preg_quote("$disk/nas", '~') . '(/|$)~', $looked));
$t->check('a dead mount: the other nodes get an ID', $text('nas/images') === ($records()['2 mount/images'] ?? '')
    && $text('apart') === ($records()['3 apart'] ?? ''));
$service();
$service();
$t->check('a dead mount: three passes ask once and sign in once, and the log says it once', OLD === $records()['1 nas']
    && 1 === $asks() && 1 === $signs(1) && 1 === $logged("$disk/nas on the storage node node1") && 1 === $logged('node1'));
$later();
$service();
$t->check('a dead mount: after the wait FOG asks again, and the log says no more', 1 === $asks() && 2 === $signs(1) && 1 === $logged('node1'));
$later();
$t->check('a dead mount: a second question in the same run is one that can end too', null === StoreNodes::session(1, "$disk/nas") && 1 === $asks());
storeSshdDead();
$later();
$service();
$t->check('the mount is back: FOG asks the node, and it keeps its ID', 0 === $asks() && OLD === $copied('nas') && OLD === $records()['1 nas']);

// Two dead pools of node 1. One has a record: the store was there before.
$reset();
foreach (['pool', 'other'] as $folder) {
    $mark($folder, null);
    $addPool(1, $folder);
}
$pass();
$had = $records();
storeSshdDead("$disk/pool", "$disk/other");
$service();
$t->check('two dead pools: the log names both, and not the folder that lives', 2 === $asks() && 1 === $logged("$disk/pool on the storage node node1")
    && 1 === $logged("$disk/other on the storage node node1") && 2 === $logged('node1'));
$t->check('two dead pools: the records stay: ' . json_encode($records()), 5 === count($had) && $had === $records());
mkdir("$disk/nas/mine");
file_put_contents("$disk/nas/mine/d1p1.img", 'data');
$out = $delete(1, 'mine');
$t->check('a dead pool: a delete in the other folder of the node works: ' . json_encode($out), FileDeleter::DELETED === $out['result'] && !is_dir("$disk/nas/mine"));
$setNode(1, 'ngmFTPPath', "$disk/pool");
$setNode(1, 'ngmRootPath', "$disk/pool");
$out = $delete(1, 'mine');
$t->check('a delete in the dead pool waits, and names it, with no new question: ' . json_encode($out), 0 === $asks()
    && FileDeleter::DELETED !== $out['result'] && FileDeleter::USED !== $out['result']
    && false !== strpos(json_encode($out, JSON_UNESCAPED_SLASHES), "$disk/pool on the storage node node1 does not answer"));

// A delete on node 1 asks node 2.
$reset();
$image();
$addImage(6, 'win2', 2);
$addImage(7, 'win3', 2);
$pass();
storeSshdDead("$disk/mount/images");
$since = microtime(true);
$out = $delete(1, 'images/win');
$took = microtime(true) - $since;
$t->check(sprintf('a delete asks for a dead mount: the files stay, and it ends (%.1f s): %s', $took, json_encode($out)), 1 === $asks()
    && $took < 20 && FileDeleter::DELETED !== $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));
$out = $delete(1, 'images/win');
$t->check('and the next one waits for the node too, with no new question: ' . json_encode($out), 0 === $asks()
    && FileDeleter::DELETED !== $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));
// Each of the three images there can have the whole store as its folder.
FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
mkdir("$disk/nas/mine");
$out = $delete(1, 'mine');
$t->check('a delete that must ask for three images on a dead mount asks once, and waits: ' . json_encode($out), 1 === $asks()
    && FileDeleter::FAILED === $out['result'] && true === $out['retry'] && is_dir("$disk/nas/mine"));
storeSshdDead();
$later();
$out = $delete(1, 'mine');
$t->check('the mount is back: the delete runs: ' . json_encode($out), FileDeleter::DELETED === $out['result'] && !is_dir("$disk/nas/mine"));

// ---- a node that stops as a whole after its first hang --------------------------------------------------------------
storeSshdDead();
$reset();
$service();
$service();
$t->check('nodes with no hang get no plain connection', [] === StoreIdSsh::$greetings && 2 === $signs(1) && 2 === $signs(3));
[$ownPort, $ownPid] = storeSshdSecond();
$reset();
$setNode(1, 'ngmSshPort', $ownPort);
$mark('pool', null);
$addPool(1, 'pool');
storeSshdDead("$disk/nas");
$asks();
StoreIdSsh::$onSignIn = static function () use ($ownPid): void {
    storeSshdFreeze($ownPid);
};
$since = microtime(true);
$said = $service();
$took = microtime(true) - $since;
$t->check(sprintf('a node stops after its first hang: the pass ends, and the queue runs (%.1f s)', $took), 1 === $asks()
    && $took < 20 && false !== strpos($said, 'to delete found'));
$t->check('a node stops: one plain connection, only to it, and no second sign-in: ' . json_encode([StoreIdSsh::$greetings, $signs(1)]), ['10.9.0.1'] === StoreIdSsh::$greetings
    && 1 === $signs(1));
$t->check('a node stops: the log names the node, once', 1 === $logged('The storage node node1 does not answer') && null === $text('pool'));
$t->check('a node stops: the other nodes get an ID', $text('nas/images') === ($records()['2 mount/images'] ?? '')
    && $text('apart') === ($records()['3 apart'] ?? ''));
$since = microtime(true);
$service();
mkdir("$disk/pool/mine");
file_put_contents("$disk/pool/mine/d1p1.img", 'data');
$setNode(1, 'ngmFTPPath', "$disk/pool");
$out = $delete(1, 'mine');
$took = microtime(true) - $since;
$t->check(sprintf('a node stops: the next pass and a delete ask it nothing (%.1f s)', $took), $took < 2 && ['10.9.0.1'] === StoreIdSsh::$greetings
    && 1 === $signs(1) && 0 === $asks());
$t->check('a node stops: the delete waits, and names the node: ' . json_encode($out), FileDeleter::FAILED === $out['result']
    && is_file("$disk/pool/mine/d1p1.img") && false !== strpos(json_encode($out), 'The storage node node1 does not answer, so FOG'));
$setNode(1, 'ngmFTPPath', "$disk/nas");
// An image on node 1 has the whole store of node 3 as its folder.
$addImage(8, 'win8', 1);
symlink("$disk/apart", "$disk/nas/win8");
mkdir("$disk/apart/gone");
file_put_contents("$disk/apart/gone/d1p1.img", 'data');
$out = $delete(3, 'gone');
$t->check('a node stops: a delete that an image there can stop waits, and names the node: ' . json_encode($out), FileDeleter::FAILED === $out['result']
    && true === $out['retry'] && is_file("$disk/apart/gone/d1p1.img") && false !== strpos($out['text'], 'The storage node node1 does not answer, so FOG'));
$later();
$since = microtime(true);
$service();
$took = microtime(true) - $since;
$t->check(sprintf('a node stops for longer than the wait: one more plain connection (%.1f s)', $took), $took < 20
    && ['10.9.0.1', '10.9.0.1'] === StoreIdSsh::$greetings && 1 === $signs(1) && 1 === $logged('The storage node node1 does not answer'));
storeSshdWake([$ownPid]);
storeSshdDead();
$later();
$service();
$t->check('the node is back: FOG signs in, and its stores get an ID', 2 === $signs(1) && 3 === count(StoreIdSsh::$greetings)
    && StoreId::isId($text('pool')) && StoreId::isId($text('nas')));
$service();
$t->check('the node is back: it has no hang now, so no plain connection', 3 === $signs(1) && 3 === count(StoreIdSsh::$greetings));
$out = $delete(3, 'gone');
$t->check('the node is back: its image needs the folder: ' . json_encode($out), FileDeleter::USED === $out['result']
    && false !== strpos($out['text'], 'id 8') && is_file("$disk/apart/gone/d1p1.img"));
// What counts as an SSH server.
/** The real client, with a wait of one second. */
class StoreHangSsh extends FOGSSH
{
    protected function greetingLimit(): int
    {
        return 1;
    }
}
$took = 0.0;
$greets = static function (string $host, int $port) use (&$took): ?bool {
    $real = new StoreHangSsh();
    $real->__set('host', $host);
    $since = microtime(true);
    $answer = $real->greets($port);
    $took = microtime(true) - $since;
    return $answer;
};
$portOf = static function ($socket): int {
    return (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
};
$answers = ["Welcome\r\nSSH-2.0-x\r\n" => true, "no SSH-2.0-x\r\n" => false, '' => false];
$server = proc_open(
    [PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
        . ' foreach (array_slice($argv, 1) as $text) { $c = stream_socket_accept($s, 60); fwrite($c, $text); fclose($c); }', '--', ...array_keys($answers)],
    [1 => ['pipe', 'w']],
    $pipes
);
$at = (int)substr((string)strrchr(trim((string)fgets($pipes[1])), ':'), 1);
foreach ($answers as $answer => $isSsh) {
    $t->check('a server that says ' . json_encode($answer), $isSsh === $greets('127.0.0.1', $at) && $took < 0.9);
}
fclose($pipes[1]);
if (is_resource($server)) {
    proc_close($server);
}
$t->check('a port that refuses is no hang', false === $greets('127.0.0.1', $closed) && $took < 0.9);
foreach (['127.0.0.1' => '127.0.0.1', '::1' => '[::1]', '[::1]' => '[::1]'] as $host => $bind) {
    $silent = @stream_socket_server("tcp://$bind:0");
    if (false === $silent) {
        echo "NOTE: no IPv6 here, so $host is not tested\n";
        continue;
    }
    $answer = $greets($host, $portOf($silent));
    $t->check(sprintf('a server at %s that says nothing hangs, and the wait ends (%.1f s)', $host, $took), null === $answer && $took > 0.9 && $took < 3
        && false !== @stream_socket_accept($silent, 0));
    fclose($silent);
}
// The kernel takes no more connections when the queue is full.
$full = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 1]]));
$queue = [];
for ($i = 0; $i < 4; $i++) {
    $queue[] = @stream_socket_client('tcp://127.0.0.1:' . $portOf($full), $code, $error, 1, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
}
$answer = $greets('127.0.0.1', $portOf($full));
$t->check(sprintf('a server that takes no connection is off, not one that hangs (%.1f s)', $took), false === $answer && $took > 0.9 && $took < 3);
$seconds = new \ReflectionMethod(FOGSSH::class, 'greetingLimit');
if (PHP_VERSION_ID < 80100) {
    $seconds->setAccessible(true);
}
$limits = [];
foreach ([60, 3] as $limit) {
    $session = new FOGSSH();
    $session->__set('limit', $limit);
    $limits[] = $seconds->invoke($session);
}
$t->check('the wait for the first line is 10 s at most', [10, 3] === $limits);

// ---- an image that has the whole store as its folder, behind a hang -------------------------------------------------
// Node 4 shows the store of node 3 as root2/whole, and that is an image there.
$reset();
$mark('root2', null);
symlink("$disk/apart", "$disk/root2/whole");
$addNode(4, 'root2');
$addImage(40, 'whole', 4);
mkdir("$disk/apart/gone");
file_put_contents("$disk/apart/gone/d1p1.img", 'data');
/** Whether the folder is there after a delete with this result. */
$stays = static function (array $out, string $result, string $has) use ($disk): bool {
    return $result === $out['result'] && false !== strpos($out['text'], $has) && is_file("$disk/apart/gone/d1p1.img");
};
$pass();
$asks();
storeSshdDead("$disk/root2");
$service();
storeSshdDead();
$isAsked = 1 === $asks();
$out = $delete(3, 'gone');
$t->check('a folder hung and answers again: the delete still waits: ' . json_encode($out), $isAsked && 0 === $asks() && true === $out['retry']
    && $stays($out, FileDeleter::FAILED, "$disk/root2 on the storage node node4 does not answer"));
$later();
$out = $delete(3, 'gone', false);
$t->check('the hang ends in the same run: the delete waits for the next run: ' . json_encode($out), $stays($out, FileDeleter::FAILED, "$disk/root2/whole on the storage node node4"));
$out = $delete(3, 'gone');
$t->check('the hang ends: in the next run the image needs the folder: ' . json_encode($out), $stays($out, FileDeleter::USED, 'id 40'));
// The node takes the connection, and nothing comes back.
[$lastPort, $lastPid] = storeSshdSecond();
$setNode(4, 'ngmSshPort', $lastPort);
$hangs = 'The storage node node4 does not answer. FOG asks it again later';
if ($canLimit) {
    // The handshake works. The home folder of the user is on a dead mount.
    StoreIdSsh::$isOld = false;
    $hung = [];
    StoreIdSsh::$onLogin = static function () use (&$hung, $lastPid): void {
        $hung = storeSshdHang(40, $lastPid);
    };
    StoreIdSsh::forget();
    // Node 3 first: it signs in before node 4.
    StoreUser::clear();
    $onLogin = StoreIdSsh::$onLogin;
    StoreIdSsh::$onLogin = static function () use ($onLogin): void {
        StoreIdSsh::$onLogin = $onLogin;
    };
    $since = microtime(true);
    $out = $delete(3, 'gone');
    $took = microtime(true) - $since;
    $t->check(sprintf('a sign-in hangs after the handshake: the delete waits, and names the node (%.1f s): %s', $took, json_encode($out)), [] !== $hung && $took < 20
        && true === $out['retry'] && $stays($out, FileDeleter::FAILED, 'The storage node node4 does not answer, so FOG') && 1 === $logged($hangs));
    storeSshdWake($hung);
    StoreIdSsh::forget();
    $out = $delete(3, 'gone');
    $t->check('a sign-in hung: the next run does not connect to the node, and waits too: ' . json_encode($out), ['10.9.0.3'] === StoreIdSsh::$connects
        && $stays($out, FileDeleter::FAILED, 'The storage node node4 does not answer, so FOG'));
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreIdSsh::$isOld = true;
}
// The first line never comes, and the server ends after the limit.
posix_kill($lastPid, SIGSTOP);
exec("(sleep 4; kill -KILL $lastPid) >/dev/null 2>&1 &");
$out = $delete(3, 'gone');
$t->check('a server hangs before its first line, and closes the connection late: the delete waits: ' . json_encode($out), true === $out['retry']
    && $stays($out, FileDeleter::FAILED, 'The storage node node4 does not answer, so FOG'));
// A node that is switched off behind a router gives no answer to a connection.
FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
$fullPort = $portOf($full);
$setNode(4, 'ngmSshPort', $fullPort);
StoreIdSsh::$timeout = 1;
StoreIdSsh::$limit = 3;
foreach (['with no hang before' => [], 'after a hang of another folder' => ["4 10.9.0.4 $fullPort" => ["$disk/root2/other" => (int)hrtime(true)]]] as $label => $kept) {
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', $kept);
    StoreIdSsh::forget();
    mkdir("$disk/apart/mine");
    $since = microtime(true);
    $out = $delete(3, 'mine');
    $took = microtime(true) - $since;
    $t->check(sprintf('a node takes no connection, %s: it is off, and holds no delete (%.1f s): %s', $label, $took, json_encode($out)), FileDeleter::DELETED === $out['result']
        && $took > 0.9 && $took < 10 && count($kept) === count(StoreIdSsh::$greetings) && null === StoreNodes::hungFolder(4, "$disk/root2"));
}
$t->check('a node takes no connection: the log names its image folder', 1 <= $logged("The storage node node4 does not say which image store is at $disk/root2."));
StoreIdSsh::$timeout = 30;
StoreIdSsh::$limit = 2;
array_map('fclose', array_filter($queue));
fclose($full);
FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);

// ---- a dead mount below a good image folder -------------------------------------------------------------------------
$reset();
$setNode(3, 'ngmSshPort', $ownPort);
// Three dead folders: one with six images, one with images two levels down, and
// one that is itself two levels down.
$dead = ['sub', 'deep', 'far/a'];
$images = ['sub/i0', 'sub/i1', 'sub/i2', 'sub/i3', 'sub/i4', 'sub/i5', 'deep/a/i0', 'deep/b/i1', 'far/a/i0', 'far/a/i1'];
foreach ($images as $i => $folder) {
    mkdir("$disk/apart/$folder", 0700, true);
    $addImage(10 + $i, $folder, 3);
}
mkdir("$disk/apart/sub2");
$pass();
$asks();
$inApart = preg_replace('~^~', "$disk/apart/", $dead);
foreach ($canLimit ? ['with ssh2_set_timeout()' => false, 'without it' => true] : ['without it' => true] as $label => $isOld) {
    StoreIdSsh::$isOld = $isOld;
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreIdSsh::forget();
    $waits = 0;
    if ($isOld) {
        storeSshdDead(...$inApart);
    } else {
        // Each call in a dead folder hangs.
        StoreIdSsh::$onCall = static function (string $address, string $path) use (&$waits, $inApart): ?string {
            foreach ($inApart as $folder) {
                if (0 === strpos($path, "$folder/")) {
                    $waits++;
                    return 'hangs';
                }
            }
            return null;
        };
    }
    @mkdir("$disk/nas/mine");
    $out = $delete(1, 'mine');
    $waits += $asks();
    $t->check("three dead folders with ten images, $label: three waits ($waits) and three sign-ins ({$signs(3)}): " . json_encode($out), 3 === $waits
        && 3 === $signs(3) && FileDeleter::FAILED === $out['result'] && is_dir("$disk/nas/mine"));
    $kept = array_map([StoreNodes::class, 'hungFolder'], [3, 3, 3], ["$disk/apart/sub/i5", "$disk/apart/deep/b/i1", "$disk/apart/far/a/i1"]);
    $t->check("three dead folders, $label: each path in them hangs", $inApart === $kept && null === StoreNodes::session(3, "$disk/apart/sub/new"));
    $isLive = StoreId::isId(StoreNodes::look(3, "$disk/apart", true));
    foreach (['sub2', 'far'] as $folder) {
        $isLive = $isLive && StoreId::NO_STORE === StoreNodes::look(3, "$disk/apart/$folder", true);
    }
    $t->check("three dead folders, $label: the image folder, sub2 and far answer", $isLive);
    StoreIdSsh::$onCall = null;
}
// The queue: two rows that must ask for the images in sub, and then one of a
// node whose store never had an ID, so it asks for no image.
mkdir("$disk/nas/mine2");
mkdir("$disk/plain/mine", 0700, true);
$addNode(4, 'plain');
$queue = $pdo->prepare(
    'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`, `fdqCreateBy`, `fdqState`, `fdqPathType`)'
    . " VALUES (?, ?, NOW() - INTERVAL 2 DAY, 'fog', 1, 'Image')"
);
foreach ([['mine', 1], ['mine2', 1], ['mine', 4]] as $row) {
    $queue->execute($row);
}
/** Which of the three folders are there. */
$left = static function () use ($disk): array {
    clearstatcache();
    return array_map('is_dir', ["$disk/nas/mine", "$disk/nas/mine2", "$disk/plain/mine"]);
};
FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
storeSshdDead("$disk/apart/sub");
$had = $left();
$said = $service();
$waits = $asks();
$t->check("the queue with a dead folder: two rows wait, the last one runs, and FOG waits once ($waits): " . json_encode($left()), [true, true, true] === $had
    && [true, true, false] === $left() && 1 === $waits && 2 === substr_count($said, "$disk/apart/sub on the storage node node3 does not answer"));
storeSshdDead();
$later();
$service();
$t->check('the dead folder is back: the queue deletes the two others', [false, false, false] === $left());
// Two dead images beside one that is the whole store of node 1 and node 2. FOG
// must see it, or it deletes a folder that this image still needs.
mkdir("$disk/apart/part/i0", 0700, true);
mkdir("$disk/apart/part/i1");
symlink("$disk/nas/images", "$disk/apart/part/i2");
foreach (['part/i0', 'part/i1', 'part/i2'] as $i => $folder) {
    $addImage(30 + $i, $folder, 3);
}
mkdir("$disk/nas/images/old");
file_put_contents("$disk/nas/images/old/d1p1.img", 'data');
storeSshdDead("$disk/apart/part/i0", "$disk/apart/part/i1");
$out = $delete(1, 'images/old');
$t->check('two dead images beside a living one: FOG sees that the living one needs the folder: ' . json_encode($out), FileDeleter::USED === $out['result']
    && false !== strpos($out['text'], 'id 32') && is_file("$disk/nas/images/old/d1p1.img") && 2 === $asks());
// A page asks only for the images with a path that overlaps: part/i0 for i0.
/** The answer of the preview for a folder of node 1, or the text of its error. */
$preview = static function (string $path) use ($disk, $port) {
    $binNeeds = [];
    try {
        return StoreUser::folderUser(1, '10.9.0.1', $port, "$disk/nas", $path, 0, $binNeeds, true);
    } catch (StoreUnread $e) {
        return $e->getMessage();
    }
};
$since = microtime(true);
$said = [$preview('i0'), $preview('mine')];
$t->check('a page with a dead image: it says so, only for that path, and does not wait: ' . json_encode($said), microtime(true) - $since < 1.5
    && 0 === $asks() && null === $said[1] && false !== strpos((string)json_encode($said[0], JSON_UNESCAPED_SLASHES), "$disk/apart/part/i0 on the storage node node3 does not answer"));

// ---- a node that hung before, and refuses now -------------------------------------------------------------------------
// The hangs of the dead folders are still kept.
StoreIdSsh::forget();
StoreNodes::clear();
posix_kill($ownPid, SIGKILL);
usleep(200000);
$said = $service();
$t->check('a node refuses: one plain connection, no sign-in, and the queue runs', ['10.9.0.3'] === StoreIdSsh::$greetings
    && ['10.9.0.1', '10.9.0.2', '10.9.0.4'] === StoreIdSsh::$connects && false !== strpos($said, 'to delete found'));
$t->check('a node refuses: the node is not kept as one that hangs', null === StoreNodes::hungFolder(3, "$disk/apart")
    && 0 === $logged('The storage node node3 does not answer. FOG asks it again later'));
$t->check('a node refuses: the next run asks it again, once', null === StoreNodes::session(3, "$disk/apart/sub2")
    && null === StoreNodes::session(3, "$disk/apart/far") && 2 === count(StoreIdSsh::$greetings));
// The hang is of a folder with no image, so it stops no delete.
FogTestHarness::setStatic(StoreNodes::class, '_hangs', ["3 10.9.0.3 $ownPort" => ["$disk/apart/other" => (int)hrtime(true)]]);
mkdir("$disk/nas/mine");
$out = $delete(1, 'mine');
$t->check('a node refuses: its images are only logged, and the delete runs: ' . json_encode($out), FileDeleter::DELETED === $out['result']
    && 3 === count(StoreIdSsh::$greetings) && 1 <= $logged("The storage node node3 does not say which image store is at $disk/apart."));

// ---- hangs that end ---------------------------------------------------------------------------------------------------
$setNode(3, 'ngmSshPort', $port);
StoreNodes::clear();
StoreIdSsh::forget();
$asks();
storeSshdDead("$disk/apart/sub");
FogTestHarness::setStatic(StoreNodes::class, '_hangs', ["3 10.9.0.3 $port" => ["$disk/apart/sub/i0" => (int)hrtime(true)]]);
$isHung = null === StoreNodes::session(3, "$disk/apart/sub") && 1 === $asks();
$later();
storeSshdDead();
StoreNodes::clear();
$isBack = null !== StoreNodes::session(3, "$disk/apart/sub");
StoreNodes::clear();
$t->check('a dead folder is back: the hangs in it are over too', $isHung && $isBack && null !== StoreNodes::session(3, "$disk/apart")
    && ['10.9.0.3', '10.9.0.3'] === StoreIdSsh::$greetings);
FogTestHarness::setStatic(StoreNodes::class, '_waitSeconds', 0);
storeSshdDead("$disk/apart/sub");
$t->check('with no wait too, one call asks for a dead folder once', null === StoreNodes::session(3, "$disk/apart/sub") && 1 === $asks());
storeSshdDead();

// ---- a person who waits: the save of a node, and the image stores on its page ------------------------------------------
// The limit of these two is 10 s, so the one of this test must be longer.
StoreIdSsh::$limit = 60;
FogTestHarness::setStatic(StoreNodes::class, '_waitSeconds', 600);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    // The web server of a node: none answers here, and nothing waits for it.
    public function isAvailable($urls, $timeout = 1, $port = -1)
    {
        return [false];
    }
});
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', new User(1));
}
/** Another request: it has no answers and no sessions. */
$request = static function (): void {
    FogTestHarness::setStatic(StoreClash::class, '_answers', []);
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreNodes::clear();
    StoreIdSsh::forget();
};
/** Node 2 has its store on record, and node 3 has a pool. */
$start = static function () use ($reset, $request, $mark, $record, $addPool): void {
    $reset();
    $mark('nas/images', OLD . "\n");
    $record(2, 'mount/images', OLD);
    $addPool(3, 'nas');
    $request();
};
/** Saves a new node of group 3 on the store of node 2. Returns 'saved' or the refusal, and the seconds. */
$save = static function (int $sshPort) use ($disk, $user): array {
    // By a name in a variable: other tests declare a class with this name, and PHPStan reads that one.
    $class = 'StorageNode';
    $new = FOGBase::getClass($class);
    foreach ([
        'name' => 'new', 'ip' => '10.9.0.9', 'path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images", 'snapinpath' => '/snapins',
        'user' => $user, 'pass' => 'p', 'sshport' => $sshPort, 'storagegroupID' => 3, 'isEnabled' => 1
    ] as $key => $value) {
        $new->set($key, $value);
    }
    $since = microtime(true);
    try {
        $said = false === $new->save() ? 'failed' : 'saved';
    } catch (\Exception $e) {
        $said = $e->getCode() . ' ' . $e->getMessage();
    }
    return [$said, microtime(true) - $since];
};
/** The image stores on the page of node 3: folder => [the label, the sentences], and the seconds. */
$states = static function () use ($disk): array {
    $since = microtime(true);
    $rows = [];
    foreach (StoreStates::listing(3) as $row) {
        $rows[str_replace("$disk/", '', $row['folder'])] = [$row['label'], implode(' ', $row['texts'])];
    }
    return [$rows, microtime(true) - $since];
};
$noAnswer = ['Not checked', 'This folder or its storage node does not answer in time. Check its disk, its network share and the SSH server of the node.'];

// A node that takes the connection and says nothing.
StoreIdSsh::$isOld = false;
[$ownPort, $ownPid] = storeSshdSecond();
$start();
[$said] = $save($ownPort);
$t->check("control: the save is refused while the node answers: $said", 0 === strpos($said, '409 This folder is the image store of the storage node node2'));
$request();
storeSshdFreeze($ownPid);
[$said, $took] = $save($ownPort);
$t->check(sprintf('a node that says nothing is saved after 10 s (%.1f s): %s', $took, $said), 'saved' === $said && $took >= 9 && $took < 15);
$t->check('a node that says nothing: one line in the log', 1 === $logged('did not answer in time'));
$start();
$setNode(3, 'ngmSshPort', $ownPort);
[$rows, $took] = $states();
storeSshdWake([$ownPid]);
$t->check(sprintf('the page of a node that says nothing waits 10 s, once for both folders (%.1f s): %s', $took, json_encode($rows)), ['apart' => $noAnswer, 'nas' => $noAnswer] === $rows
    && $took >= 9 && $took < 15);

// A dead folder, and an ext-ssh2 that cannot limit a call.
StoreIdSsh::$isOld = true;
$start();
storeSshdDead("$disk/nas/images");
[$said, $took] = $save($port);
$t->check(sprintf('a new node with a dead folder is saved after 10 s (%.1f s): %s', $took, $said), 'saved' === $said && $took >= 9 && $took < 15);
$start();
storeSshdDead("$disk/apart");
[$rows, $took] = $states();
$t->check(sprintf('the page of a node with a dead folder waits 10 s, and shows the other folder (%.1f s): %s', $took, json_encode($rows)), $noAnswer === $rows['apart']
    && 'New' === $rows['nas'][0] && $took >= 9 && $took < 15);
storeSshdDead();

$t->finish();
