<?php
/**
 * A whole move of an image to another storage pool (#3128) through a real
 * database, a real sshd, the real FOGSSH and the real program on the node. The
 * path of the image has a space, quotes and an umlaut, and the locale is C.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-current-move-sftp-db.test.php
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP current image move SFTP: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-move-rig.php';

use FOG\Service\FileDeleter;
use FOG\Util\ImageMoveFiles;
use FOG\Util\ImageMoveJob;

$r = new IejRig('movesftp');
$m = new MoveRig($r);
require_once __DIR__ . '/lib/image-move-sshd.php';
[$work, $port, $user] = moveSshdStart('current image move');
$t = new FogChecks();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new MoveSshdSsh());
$ssh = moveSshdSession($user, $port);

// ==== The rename.
mkdir("$work/source/win11/empty", 0755, true);
file_put_contents("$work/source/win11/d1p1.img", 'x');
$files = new ImageMoveFiles($ssh, static function (): void {
});
$list = $files->listing("$work/source/win11");
$t->check('the list has the files and the empty folders', ['d1p1.img', 'empty'] === array_keys((array)$list) && null === $list['empty'] && 1 === $list['d1p1.img'][0]);
$t->check('a rename', $ssh->publishCurrentMove("$work/source/win11", "$work/target") && $files->listing("$work/target") === $list && !file_exists("$work/source/win11"));
foreach ([
    'an empty folder' => static function (string $to): void {
        mkdir($to);
    }, 'a full folder' => static function (string $to): void {
        mkdir("$to/in", 0755, true);
    }, 'a file' => 'touch', 'a link' => static function (string $to): void {
        symlink('/nowhere', $to);
    }
] as $what => $make) {
    $to = "$work/blocked" . md5($what);
    $make($to);
    foreach (['publishCurrentMove', 'sftp_rename'] as $call) {
        $said = '';
        try {
            @$ssh->$call("$work/target", $to);
        } catch (\RuntimeException $error) {
            $said = $error->getMessage();
        }
        clearstatcache();
        $t->check("$call cannot replace $what", ('publishCurrentMove' === $call) === (false !== strpos($said, $to)) && is_file("$work/target/d1p1.img") && filetype($to) === ['an empty folder' => 'dir', 'a full folder' => 'dir', 'a file' => 'file', 'a link' => 'link'][$what]);
    }
}
$t->check('a rename that the node refuses is no unknown', !$ssh->publishCurrentMove("$work/target", "$work/none/there") && is_file("$work/target/d1p1.img"));
$ssh->assertCurrentMoveMounts($work, "$work/target");
$isThrown = false;
try {
    $ssh->assertCurrentMoveMounts('/', '/proc');
} catch (\RuntimeException $error) {
    $isThrown = true;
}
$t->check('a mount is seen', $isThrown);
$ssh->disconnect();
foreach (['before' => 'target', 'after' => 'other'] as $when => $place) {
    $lost = clone $ssh;
    $lost->connect('', $port);
    $lost->sftp();
    StoreIdSsh::$onCall = static function () use ($when, $work): ?string {
        clearstatcache();
        return 'before' === $when || is_dir("$work/other") ? 'closed' : null;
    };
    $isThrown = false;
    try {
        $lost->publishCurrentMove("$work/target", "$work/other");
    } catch (\RuntimeException $error) {
        $isThrown = true;
    }
    StoreIdSsh::$onCall = null;
    $t->check("a session that is gone $when the rename is no refusal", $isThrown && is_file("$work/$place/d1p1.img"));
}

// ==== The whole move.
setlocale(LC_ALL, 'C');
$path = "W\xc3\xafn 'x' \$HOME";
$m->seed($path);
$r->sql("UPDATE nfsGroupMembers SET ngmSshPort = $port, ngmUser = '$user'");
$old = $m->from . '/' . $path;
$new = $m->to . '/' . $path;
touch("$work/hold");
ImageMoveJob::request(1, 1, MoveRig::TO);
$m->until('copying');
$m->pass();
// The hold file keeps the copy open, so this pass ended before the copy.
$t->check('the service does not wait for the copy: ' . $m->reason(), 'copying' === $m->state() && is_file("$work/hold"));
$isRunning = moveUntil(static function () use ($work): bool {
    return is_file("$work/child");
});
$m->pass();
$t->check('the next look finds it, and starts no other', $isRunning && 'copying' === $m->state() && '1' === (string)$r->one('SELECT imjStarts FROM imageMoveJobs')
    && !file_exists($new));
$r->put('n1/unused/d1p1.img');
$needs = [];
$node = (object)['id' => 1, 'name' => 'node1', 'user' => $user, 'pass' => 'p', 'ip' => '10.0.0.1', 'ftppath' => $m->from, 'sshport' => $port, 'storagegroupID' => 1];
$said = FileDeleter::deleteOnNode('Image', 'unused', 1, $node, $needs);
$t->check('FOGFileDeleter deletes another folder while the copy runs: ' . $said['text'], FileDeleter::DELETED === $said['result'] && !$r->has('n1/unused')
    && 'copying' === $m->state());
unlink("$work/hold");
$t->check('the switch: ' . $m->reason(), moveUntil(static function () use ($m): bool {
    return 'copying' !== $m->pass();
}) && $m->until('switched') && MoveRig::isWhole($new) && MoveRig::isWhole($old) && 52 === $m->pool());
$t->check('the old folder goes aside: ' . $m->reason(), 'retiring' === $m->pass() && !file_exists($old) && MoveRig::isWhole($m->aside('old')));
$aside = $m->aside('old');
$t->check('and it is deleted: ' . $m->reason(), '' === $m->pass() && !file_exists($aside) && !file_exists(dirname($aside)) && MoveRig::isWhole($new)
    && 0 === strpos($m->audit(), 'image.move.completed') && [] === (glob("$work/home/.fog-image-move/*") ?: []));
$t->check('a copy that matches every hash stays Verified', 'verified' === $r->one('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1'));

// ==== Cancel while the copy runs.
$m->seed();
$r->sql("UPDATE nfsGroupMembers SET ngmSshPort = $port, ngmUser = '$user'");
@unlink("$work/child");
touch("$work/hold");
ImageMoveJob::request(1, 1, MoveRig::TO);
$m->until('copying');
$m->pass();
moveUntil(static function () use ($work): bool {
    return is_file("$work/child");
});
$copy = $m->aside('new');
$t->check('the copy is there', is_dir($copy));
ImageMoveJob::cancel(1);
$t->check('a cancel stops the copy, and the program removes its own part', moveUntil(static function () use ($copy): bool {
    return !file_exists($copy);
}) && MoveRig::isWhole($m->from . '/win11') && '' === $m->state() && !$m->isFenced());
@unlink("$work/hold");
$t->finish();
