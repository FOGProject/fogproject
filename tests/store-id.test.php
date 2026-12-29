<?php
/**
 * StoreId reads and writes the ID of an image store in its .mntcheck (#4177).
 *
 * The real FOGSSH runs against a real sshd (tests/lib/store-sshd-rig.php).
 *
 * Checks that:
 *  - read() tells an ID, an empty or partial file, a missing file and "nobody
 *    can tell" apart;
 *  - ensure() repairs only an empty or partial file, never makes one, and
 *    gives the same ID twice;
 *  - isShared() knows one folder through two paths from a copy, says null when
 *    a side does not answer, and leaves no probe file;
 *  - a storage node does nothing.
 *
 * Needs ext-ssh2 and sshd. A run without them prints SKIP.
 *
 * Usage: php tests/store-id.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Service\NodeWrites;
use FOG\Util\StoreId;

FogTestHarness::boot('store-id');
require_once __DIR__ . '/lib/store-sshd-rig.php';
$db = FogTestHarness::fakeDb();
// No storage node has 127.0.0.1, so FOGSSH keeps no host key.
$db->pdo->rowCount = 0;
NodeWrites::useForTest(null, false);
[$work, $port, $user] = storeSshdStart('store ID');
$t = new FogChecks();

/** A session whose lookup dies after the probe file is written. */
class StoreIdBrokenSsh extends StoreIdSsh
{
    public function isGone(string $path): bool
    {
        throw new \RuntimeException('dropped');
    }
}
$shared = new StoreIdSsh();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $shared);

$node = (object)[
    'id' => 7,
    'user' => $user,
    'pass' => 'unused',
    'ip' => '127.0.0.1',
    'sshport' => $port,
];
$ssh = StoreId::connect($node);
if (!$t->check('the sshd of the test takes a sign-in: ' . @file_get_contents("$work/sshd.log"), null !== $ssh)) {
    $t->finish();
}

/** A store folder with a .mntcheck of some text, or none for null. */
$store = static function (string $name, ?string $text) use ($work): string {
    mkdir("$work/$name");
    if (null !== $text) {
        file_put_contents("$work/$name/.mntcheck", $text);
    }
    return "$work/$name";
};
$text = static function (string $folder): string {
    return (string)file_get_contents("$folder/.mntcheck");
};
$id = str_repeat('0123456789abcdef', 2);

// ---- read() -------------------------------------------------------------------
$dir = $store('id', $id);
$t->check('an ID', $id === StoreId::read($ssh, $dir));
$t->check('an ID with one newline, and a folder with a slash', $id === StoreId::read($ssh, $store('nl', "$id\n") . '/'));
$t->check('an empty file', StoreId::EMPTY_FILE === StoreId::read($ssh, $store('empty', '')));
$t->check('one newline', StoreId::EMPTY_FILE === StoreId::read($ssh, $store('newline', "\n")));
$t->check('no file', StoreId::NO_FILE === StoreId::read($ssh, $store('nofile', null)));
$t->check('no folder', StoreId::NO_FILE === StoreId::read($ssh, "$work/nofolder"));

// ---- other text stays as it is ------------------------------------------------
foreach ([
    'words' => "keep me\n",
    'two newlines' => "$id\n\n",
    'upper case' => strtoupper($id),
    'a part with a newline' => "abc\n",
    '33 characters' => $id . '0',
    'over 64 bytes' => str_repeat('a', 65),
] as $label => $other) {
    $dir = $store('other-' . str_replace(' ', '-', $label), $other);
    $t->check("$label: nobody can tell, and it is not replaced", null === StoreId::read($ssh, $dir)
        && null === StoreId::ensure($ssh, $node, $dir) && $other === $text($dir));
}

// ---- a link -------------------------------------------------------------------
$dir = $store('link', null);
symlink("$work/id/.mntcheck", "$dir/.mntcheck");
$t->check('a link is not read', null === StoreId::read($ssh, $dir) && null === StoreId::ensure($ssh, $node, $dir));

// ---- unreadable ---------------------------------------------------------------
if (0 !== posix_geteuid()) {
    $dir = $store('noread', $id);
    chmod("$dir/.mntcheck", 0);
    $t->check('an unreadable file is not a missing one', null === StoreId::read($ssh, $dir));
    $dir = $store('nosearch', $id);
    chmod($dir, 0);
    $t->check('a file in an unreadable folder is not a missing one', null === StoreId::read($ssh, $dir));
    chmod($dir, 0700);
}

// ---- a file that changes between the look and the write ------------------------
$other = 'fedcba9876543210fedcba9876543210';
foreach (['the text of a person' => "mounted by hand, keep this\n", 'the ID of another node' => $other] as $label => $new) {
    $dir = $store('race-' . strlen($new), '');
    StoreIdSsh::$before = static function () use ($dir, $new): void {
        file_put_contents("$dir/.mntcheck", $new);
    };
    $got = StoreId::ensure($ssh, $node, $dir);
    $t->check("$label is not overwritten", $new === $text($dir) && ($new === $other ? $other : null) === $got);
}
$dir = $store('race-gone', '');
StoreIdSsh::$before = static function () use ($dir): void {
    unlink("$dir/.mntcheck");
};
$t->check('a file that goes away is not made again', StoreId::NO_FILE === StoreId::ensure($ssh, $node, $dir)
    && !file_exists("$dir/.mntcheck"));
if (0 !== posix_geteuid()) {
    $dir = $store('nowrite', '');
    chmod("$dir/.mntcheck", 0400);
    $db->pdo->log = [];
    $t->check('an ID that was not written is not stored', StoreId::EMPTY_FILE === StoreId::ensure($ssh, $node, $dir)
        && [] === preg_grep('/^INSERT/', $db->pdo->log));
}

// ---- a session of its own ------------------------------------------------------
$shared->__set('host', $node->ip);
$shared->connect('', $port);
$own = StoreId::connect($node);
$own->disconnect();
$t->check('the shared session is another one, and still open', $own !== $shared && false !== @$shared->sftp_stat($work));

// ---- ensure() -----------------------------------------------------------------
foreach (['an empty file' => '', 'one newline' => "\n", 'a part of an ID' => substr($id, 0, 31), 'one character' => 'a'] as $label => $have) {
    $dir = $store('ensure-' . str_replace(' ', '-', $label), $have);
    $inode = fileinode("$dir/.mntcheck");
    $db->pdo->log = [];
    $new = StoreId::ensure($ssh, $node, $dir);
    clearstatcache();
    $t->check("$label gets an ID in the same file", StoreId::isId($new) && $new === $text($dir)
        && $inode === fileinode("$dir/.mntcheck"));
    $t->check("$label: the ID is stored", 1 === count(preg_grep('/^INSERT INTO `imageStorePlaces`/', $db->pdo->log)));
    $t->check("$label: a second call gives the same ID", $new === StoreId::ensure($ssh, $node, $dir) && $new === $text($dir));
}
$dir = $store('ensure-none', null);
$db->pdo->log = [];
$t->check('a missing file is not made', StoreId::NO_FILE === StoreId::ensure($ssh, $node, $dir)
    && !file_exists("$dir/.mntcheck") && [] === preg_grep('/imageStorePlaces/', $db->pdo->log));

// ---- isShared() ---------------------------------------------------------------
$real = $store('real', $id);
symlink($real, "$work/alias");
$copy = $store('copy', $id);
$second = StoreId::connect($node);
$t->check('one folder through two paths is shared', true === StoreId::isShared($ssh, $real, $second, "$work/alias"));
$t->check('a copied folder is not', false === StoreId::isShared($ssh, $real, $second, $copy));
$t->check('a second folder that is not there says nothing', null === StoreId::isShared($ssh, $real, $second, "$work/nofolder"));
$t->check('a first folder that is not there says nothing', null === StoreId::isShared($ssh, "$work/nofolder", $second, $real));
StoreIdSsh::forget();
$t->check('one probe file for many folders, and an answer for each', ['a' => true, 'b' => false, 'c' => null] === StoreId::sharedWith(
    $ssh,
    $real,
    ['a' => [$second, "$work/alias"], 'b' => [$second, $copy], 'c' => [$second, "$work/nofolder"]]
) && 1 === count(StoreIdSsh::$probes));
if (0 !== posix_geteuid()) {
    chmod($copy, 0);
    $t->check('a folder that cannot be read says nothing', null === StoreId::isShared($ssh, $real, $second, $copy));
    chmod($copy, 0700);
}
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdBrokenSsh());
$broken = StoreId::connect($node);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdSsh());
$t->check('a lookup that dies says nothing', null !== $broken
    && null === StoreId::isShared($ssh, $real, $broken, $copy));
$off = StoreId::connect($node);
$off->disconnect();
$t->check('the second side is off: nobody can tell', null === StoreId::isShared($ssh, $real, $off, $copy));
$t->check('the first side is off: nobody can tell', null === StoreId::isShared($off, $real, $second, $copy));
$t->check('a session that is off reads nothing', null === StoreId::read($off, $real));
$t->check(
    'no probe file is left behind',
    [] === glob("$work/*/.fogstore-*")
);

// ---- a server that is off -----------------------------------------------------
$closed = (object)((array)$node);
$closed->sshport = storeSshdClosedPort();
set_error_handler(static function (): bool {
    return true;
});
$none = StoreId::connect($closed);
restore_error_handler();
$t->check('a server that is off gives no session', null === $none);

// ---- a storage node -----------------------------------------------------------
NodeWrites::useForTest(null, true);
$dir = $store('onnode', '');
$db = FogTestHarness::fakeDb();
StoreId::store(7, $dir, $id);
StoreId::remove(7, $dir);
$t->check('a storage node opens no session, reads nothing and writes nothing', null === StoreId::connect($node)
    && null === StoreId::read($ssh, $dir) && null === StoreId::ensure($ssh, $node, $dir) && '' === $text($dir)
    && null === StoreId::isShared($ssh, $real, $second, $copy) && [] === $db->pdo->log);
try {
    StoreId::places($id);
    $isRefused = false;
} catch (\LogicException $e) {
    $isRefused = true;
}
$t->check('a storage node gets no answer that reads as "nobody has it"', $isRefused);

$t->finish();
