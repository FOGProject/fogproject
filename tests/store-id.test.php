<?php
/**
 * StoreId reads and writes the ID of an image store in its .fog-store-id
 * (#4177).
 *
 * The real FOGSSH runs against a real sshd (tests/lib/store-sshd-rig.php).
 *
 * Checks that:
 *  - look() tells an ID, a store with no ID, a folder that is no store, other
 *    text and "nobody can tell" apart;
 *  - ensure() makes or repairs the ID file, but only beside a .mntcheck, never
 *    over a valid ID, and never writes into .mntcheck. It writes an ID that the
 *    store had only when the second copy has it;
 *  - of two nodes that make the file at once, one wins;
 *  - a share that goes or comes back between two steps leaves no ID in the
 *    local folder below it;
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
use FOG\Util\StorePlaces;

FogTestHarness::boot('store-id');
require_once __DIR__ . '/lib/store-sshd-rig.php';
$db = FogTestHarness::fakeDb();
// No storage node has 127.0.0.1, so FOGSSH keeps no host key.
$db->pdo->rowCount = 0;
NodeWrites::useForTest(null, false);
[$work, $port, $user] = storeSshdStart('store ID');
StoreId::$waitMicroseconds = 20000;
$t = new FogChecks();

/** A session whose lookup dies after the probe file is written. */
class StoreIdBrokenSsh extends StoreIdSsh
{
    public function isGone(string $path): bool
    {
        throw new \RuntimeException('dropped');
    }
}
/** A session that runs something once, just before the next look at a .mntcheck. */
class StoreIdLateSsh extends StoreIdSsh
{
    /** @var callable|null */
    public static $late = null;
    public function __call($func, $args)
    {
        if ('sftp_lstat' === $func && null !== self::$late && '.mntcheck' === basename((string)$args[0])) {
            $run = self::$late;
            self::$late = null;
            $run();
        }
        return parent::__call($func, $args);
    }
}
/** An open file with 32 bytes, whose read gives none of them. It counts the writes. */
class StoreIdShortFile
{
    /** @var int */
    public static $opened = 0;
    /** @var int */
    public static $writes = 0;
    /** @var resource|null set by PHP */
    public $context;
    public function stream_open(): bool
    {
        self::$opened++;
        return true;
    }
    public function stream_read(): string
    {
        return '';
    }
    public function stream_eof(): bool
    {
        return true;
    }
    public function stream_stat(): array
    {
        return ['size' => 32];
    }
    public function stream_seek(): bool
    {
        return true;
    }
    public function stream_tell(): int
    {
        return 0;
    }
    public function stream_write(string $text): int
    {
        self::$writes++;
        return strlen($text);
    }
}
stream_wrapper_register('storeshort', StoreIdShortFile::class);
/** A session that runs something once, just before one of its calls to the node. */
class StoreIdStepSsh extends StoreIdSsh
{
    /** @var callable|null */
    public static $run = null;
    /** @var int the calls before $run */
    public static $left = 0;
    /** @var int the most bytes that a read asked for */
    private static $_longest = 0;
    /** @var int the files that are opened before the next one is a StoreIdShortFile, -1 for none */
    public static $short = -1;
    public function readRange(string $path, int $offset, int $length): string
    {
        self::$_longest = max($length, self::$_longest);
        return parent::readRange($path, $offset, $length);
    }
    /** The most bytes that a read of any session of this class asked for. */
    public static function longest(): int
    {
        return self::$_longest;
    }
    public function sftpUrl($path)
    {
        $url = parent::sftpUrl($path);
        return 0 === self::$short-- ? 'storeshort://file' : $url;
    }
    public function within(callable $call, $failed, string $path = '')
    {
        if (null !== self::$run && 0 === self::$left--) {
            $run = self::$run;
            self::$run = null;
            $run();
        }
        return parent::within($call, $failed, $path);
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

/** A store folder with a .mntcheck, and a .fog-store-id of some text, or none for null. */
$store = static function (string $name, ?string $text, ?string $mark = '') use ($work): string {
    mkdir("$work/$name");
    if (null !== $mark) {
        file_put_contents("$work/$name/.mntcheck", $mark);
    }
    if (null !== $text) {
        file_put_contents("$work/$name/.fog-store-id", $text);
    }
    return "$work/$name";
};
/** The bytes of the ID file, or of its copy. '' for no file. */
$bytes = static function (string $folder, string $file = '.fog-store-id'): string {
    clearstatcache();
    return (string)@file_get_contents("$folder/$file");
};
/** The ID in the first line of the ID file, or all of its bytes when there is none. */
$text = static function (string $folder, string $file = '.fog-store-id') use ($bytes): string {
    $all = $bytes($folder, $file);
    return 1 === preg_match('/\A([0-9a-f]{32})\n/', $all, $found) ? $found[1] : $all;
};
/** Writes the second copy of the ID of a store. */
$copied = static function (string $folder, string $id): void {
    file_put_contents("$folder/.fog-store-id.copy", $id);
};
$id = str_repeat('0123456789abcdef', 2);
$other = 'fedcba9876543210fedcba9876543210';

// ---- copied() -------------------------------------------------------------------
$dir = $store('nocopy', null);
$isUnread = true;
$t->check('no copy: that is no error', null === StoreId::copied($ssh, $dir, $isUnread) && !$isUnread);
if (0 !== posix_geteuid()) {
    chmod($dir, 0000);
    $t->check('nobody can tell whether there is a copy', null === StoreId::copied($ssh, $dir, $isUnread) && $isUnread);
    chmod($dir, 0700);
}

// ---- look() -------------------------------------------------------------------
$t->check('an ID', $id === StoreId::look($ssh, $store('id', $id)));
$t->check('an ID with one newline, and a folder with a slash', $id === StoreId::look($ssh, $store('nl', "$id\n") . '/'));
foreach (['one more newline' => "\n", 'more text' => "text of a person\n", 'much more text' => str_repeat("text\n", 100)] as $label => $more) {
    $dir = $store('more-' . str_replace(' ', '-', $label), "$id\n$more");
    $copied($dir, "$other\n$more");
    $t->check("only the first line counts, for the ID and its copy: $label", $id === StoreId::look($ssh, $dir) && $other === StoreId::copied($ssh, $dir));
    $t->check("an ID and $label: the file stays as it is", $id === StoreId::ensure($ssh, 7, $dir) && "$id\n$more" === $bytes($dir));
}
$t->check('an ID with no .mntcheck is an ID too', $id === StoreId::look($ssh, $store('nomark', $id, null)));
$t->check('a .mntcheck and no ID file', StoreId::NO_ID === StoreId::look($ssh, $store('nofile', null)));
$t->check('a .mntcheck with other text and no ID file', StoreId::NO_ID === StoreId::look($ssh, $store('marktext', null, "mounted\n")));
$t->check('an ID in .mntcheck is no ID', StoreId::NO_ID === StoreId::look($ssh, $store('markid', null, $id)));
$t->check('an empty ID file', StoreId::NO_ID === StoreId::look($ssh, $store('empty', '')));
$t->check('one newline', StoreId::NO_ID === StoreId::look($ssh, $store('newline', "\n")));
$t->check('a part of an ID, and more lines', StoreId::NO_ID === StoreId::look($ssh, $store('part', "abc\nmore\n")));
$t->check('neither file', StoreId::NO_STORE === StoreId::look($ssh, $store('neither', null, null)));
$t->check('no folder', StoreId::NO_STORE === StoreId::look($ssh, "$work/nofolder"));
$t->check('an empty ID file and no .mntcheck', StoreId::OTHER === StoreId::look($ssh, $store('emptynomark', '', null)));

// ---- the dev folder of a store is no store ------------------------------------
foreach ([
    'the ID of the store' => [$id, $id, StoreId::NO_STORE],
    'no ID file' => [$id, null, StoreId::NO_STORE],
    'other text in an ID file' => [$id, 'text', StoreId::NO_STORE],
    'an ID, and the store lost its ID' => [null, $id, StoreId::NO_STORE],
    'an ID, and other text in the store' => ['text', $id, StoreId::NO_STORE],
    'an ID of its own' => [$id, $other, $other]
] as $label => list($top, $have, $answer)) {
    $dir = $store("dev-$label", $top);
    $store("dev-$label/dev", $have);
    $t->check("dev has a .mntcheck and $label", $answer === StoreId::look($ssh, "$dir/dev") && $answer === StoreId::look($ssh, "$dir/dev/"));
}
$dir = $store('dev-alone', null, null);
$store('dev-alone/dev', $id);
$t->check('a store with the name dev in a folder that is none', $id === StoreId::look($ssh, "$dir/dev"));

// ---- other text is overwritten in its file, with the ID that the store had --------
foreach ([
    'words' => "keep me\n",
    'upper case' => strtoupper($id),
    '33 characters' => $id . '0',
    'an ID and a carriage return' => "$id\r\n",
    'an ID and more on its line' => "$id  .fog-store-id\n",
    'an ID on the second line' => "text\n$id\n",
    '40 bytes' => str_repeat('b', 40),
    '64 bytes' => str_repeat('b', 64),
    'over 64 bytes' => str_repeat('a', 65),
    'many lines' => str_repeat("a line of a person\n", 200)
] as $label => $have) {
    $dir = $store('other-' . str_replace(' ', '-', $label), $have, 'mark');
    $t->check("$label: other text", StoreId::OTHER === StoreId::look($ssh, $dir));
    $t->check("$label, and no copy of the ID: nothing is written", StoreId::OTHER === StoreId::ensure($ssh, 7, $dir, $other) && $have === $text($dir));
    $copied($dir, $other);
    $db->pdo->log = [];
    $inode = fileinode("$dir/.fog-store-id");
    $t->check(
        "$label: the ID that the store had is written again, and .mntcheck stays",
        $other === StoreId::ensure($ssh, 7, $dir, $other) && $other === $text($dir)
            && 'mark' === file_get_contents("$dir/.mntcheck") && [] === preg_grep('/^INSERT/', $db->pdo->log)
    );
    $t->check("$label: the file is the same one, and the text after byte 33 stays", "$other\n" . substr($have, 33) === $bytes($dir)
        && $inode === fileinode("$dir/.fog-store-id"));
    $dir = $store('first-' . str_replace(' ', '-', $label), $have);
    $new = StoreId::ensure($ssh, 7, $dir);
    $t->check("$label, and the store had no ID: it gets one", StoreId::isId($new) && "$new\n" . substr($have, 33) === $bytes($dir));
}
$dir = $store('other-nomark', 'text', null);
$t->check('other text and no .mntcheck: nothing is written', StoreId::OTHER === StoreId::ensure($ssh, 7, $dir) && 'text' === $text($dir)
    && !file_exists("$dir/.mntcheck"));

// ---- a link and a folder with the name -----------------------------------------------
$dir = $store('link', null);
symlink("$work/id/.fog-store-id", "$dir/.fog-store-id");
$t->check('a link is not read', StoreId::OTHER === StoreId::look($ssh, $dir));
$new = StoreId::ensure($ssh, 7, $dir);
clearstatcache();
$t->check('a link is replaced, and the file that it names stays', StoreId::isId($new) && $new !== $id && $new === $text($dir)
    && !is_link("$dir/.fog-store-id") && $id === $text("$work/id"));
file_put_contents("$work/target", 'the text of another file');
$dir = $store('linktext', null);
symlink("$work/target", "$dir/.fog-store-id");
$t->check('a link to other text is replaced too, and that file stays', StoreId::isId(StoreId::ensure($ssh, 7, $dir)) && StoreId::isId($text($dir))
    && !is_link("$dir/.fog-store-id") && 'the text of another file' === file_get_contents("$work/target"));
$dir = $store('folder', null);
mkdir("$dir/.fog-store-id");
touch("$dir/.fog-store-id/keep");
$t->check('a folder stays, with its content', StoreId::OTHER === StoreId::ensure($ssh, 7, $dir) && is_file("$dir/.fog-store-id/keep"));
$dir = $store('emptyfolder', null);
mkdir("$dir/.fog-store-id");
$t->check('an empty folder stays too', StoreId::OTHER === StoreId::ensure($ssh, 7, $dir) && is_dir("$dir/.fog-store-id"));
$dir = $store('marklink', null, null);
symlink("$work/id/.mntcheck", "$dir/.mntcheck");
$t->check('a .mntcheck that is a link says nothing', StoreId::OTHER === StoreId::ensure($ssh, 7, $dir) && '' === $text($dir));

// ---- unreadable ---------------------------------------------------------------
if (0 !== posix_geteuid()) {
    $dir = $store('noread', $id);
    chmod("$dir/.fog-store-id", 0);
    $t->check('an unreadable file is not a missing one', null === StoreId::look($ssh, $dir));
    $dir = $store('nosearch', $id);
    chmod($dir, 0);
    $t->check('a file in an unreadable folder is not a missing one', null === StoreId::look($ssh, $dir));
    chmod($dir, 0700);
}

// ---- another node writes between the look and the write -------------------------
// How many times a file is opened before the write opens it: other text is read
// by the first look, and by the look of the write.
foreach (['an empty file' => ['', 0], 'no file' => [null, 0], 'other text' => ['text', 1], 'other text at the last moment' => ['text', 2]] as $label => list($have, $reads)) {
    $dir = $store('race-' . str_replace(' ', '-', $label), $have);
    $hook = static function () use (&$hook, &$reads, $dir, $other): void {
        if (0 === $reads--) {
            file_put_contents("$dir/.fog-store-id", $other);
            return;
        }
        StoreIdSsh::$before = $hook;
    };
    StoreIdSsh::$before = $hook;
    $t->check("$label: the ID that another node wrote stays, and it is the answer", $other === StoreId::ensure($ssh, 7, $dir) && $other === $text($dir)
        && $reads < 0);
}
// The look at other text ends before the one at .mntcheck, which is the first
// step of the write.
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdLateSsh());
$late = StoreId::connect($node);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $shared);
$dir = $store('race-late', 'text');
StoreIdLateSsh::$late = static function () use ($dir, $other): void {
    file_put_contents("$dir/.fog-store-id", $other);
};
$t->check('other text, and the ID of another node just before the write: it stays', null !== $late
    && $other === StoreId::ensure($late, 7, $dir) && $other === $text($dir));
$dir = $store('race-unmount', null);
$t->check('.mntcheck goes just before the write: nothing is made', null !== $late && (static function () use ($late, $dir): bool {
    // At the second look at it: the first one is still that of look().
    StoreIdLateSsh::$late = static function () use ($dir): void {
        StoreIdLateSsh::$late = static function () use ($dir): void {
            unlink("$dir/.mntcheck");
        };
    };
    return StoreId::NO_STORE === StoreId::ensure($late, 7, $dir) && !file_exists("$dir/.fog-store-id");
})());
$dir = $store('race-text', '');
StoreIdSsh::$before = static function () use ($dir): void {
    file_put_contents("$dir/.fog-store-id", 'a person');
};
$t->check('the text of a person that comes now is overwritten', StoreId::isId(StoreId::ensure($ssh, 7, $dir)) && StoreId::isId($text($dir)));
$dir = $store('exclusive', 'here');
$t->check('mode "x" does not open a file that is there', false === @fopen($ssh->sftpUrl("$dir/.fog-store-id"), 'x') && 'here' === $text($dir));
if (0 !== posix_geteuid()) {
    foreach (['' => 'nowrite', 'text' => 'nowrite-text'] as $have => $name) {
        $dir = $store($name, $have);
        chmod("$dir/.fog-store-id", 0400);
        chmod($dir, 0500);
        $db->pdo->log = [];
        $live = StoreId::ensure($ssh, 7, $dir);
        chmod($dir, 0700);
        $t->check("$name: an ID that was not written is not stored", !StoreId::isId($live) && $have === $text($dir)
            && [] === preg_grep('/^INSERT/', $db->pdo->log));
    }
    foreach (['an empty file' => '', 'other text' => 'text'] as $label => $have) {
        $dir = $store("readonly-$label", $have);
        chmod("$dir/.fog-store-id", 0400);
        $t->check("$label that does not open for writing is replaced", StoreId::isId(StoreId::ensure($ssh, 7, $dir)) && StoreId::isId($text($dir)));
    }
}

// ---- a session of its own ------------------------------------------------------
$shared->__set('host', $node->ip);
$shared->connect('', $port);
$own = StoreId::connect($node);
$own->disconnect();
$t->check('the shared session is another one, and still open', $own !== $shared && false !== @$shared->sftp_stat($work));

// ---- ensure() -----------------------------------------------------------------
foreach ([
    'no file' => null, 'an empty file' => '', 'one newline' => "\n", 'a part of an ID' => substr($id, 0, 31), 'one character' => 'a'
] as $label => $have) {
    $dir = $store('ensure-' . str_replace(' ', '-', $label), $have, "text of a person\n");
    $inode = null === $have ? 0 : fileinode("$dir/.fog-store-id");
    $db->pdo->log = [];
    $new = StoreId::ensure($ssh, 7, $dir);
    clearstatcache();
    $t->check("$label gets an ID" . ($inode ? ', in the same file' : ''), StoreId::isId($new) && $new === $text($dir)
        && (!$inode || $inode === fileinode("$dir/.fog-store-id")));
    $t->check("$label: .mntcheck stays", "text of a person\n" === file_get_contents("$dir/.mntcheck"));
    $t->check("$label: the ID is stored", 1 === count(preg_grep('/^INSERT INTO `imageStorePlaces`/', $db->pdo->log)));
    $t->check("$label: a second call gives the same ID", $new === StoreId::ensure($ssh, 7, $dir) && $new === $text($dir));
    $t->check("$label: each account can read the file", 0644 === (fileperms("$dir/.fog-store-id") & 0777));
}
$dir = $store('ensure-private', 'text');
chmod("$dir/.fog-store-id", 0600);
$t->check('other text in a private file: each account can read the ID', StoreId::isId(StoreId::ensure($ssh, 7, $dir))
    && 0644 === (fileperms("$dir/.fog-store-id") & 0777));
$dir = $store('ensure-none', null, null);
$db->pdo->log = [];
$t->check('with no .mntcheck nothing is made', StoreId::NO_STORE === StoreId::ensure($ssh, 7, $dir)
    && [] === glob("$dir/{,.}[!.]*", GLOB_BRACE) && [] === preg_grep('/imageStorePlaces/', $db->pdo->log));

// ---- a share that goes or comes between two steps --------------------------------
// The path is a link: to the store while the share is on, and to the local folder
// below it while it is off.
$turn = static function (string $to) use ($work): void {
    @unlink("$work/path");
    symlink("$work/$to", "$work/path");
    clearstatcache(true);
};
/**
 * Runs a step with a share that changes. $at: the first lookup of a file with
 * this name after the new file is there, or null for no second change.
 */
$flap = static function (string $case, string $file, bool $isOff, ?string $at, callable $step) use ($turn): void {
    $turn("$case-share");
    StoreIdSsh::$onStat = null;
    // Just before the new file is made, and not at a read of it.
    $hook = static function (string $path) use (&$hook, $case, $file, $isOff, $at, $turn): void {
        if ($file !== basename($path) || file_exists($path)) {
            StoreIdSsh::$before = $hook;
            return;
        }
        $isOff && $turn("$case-local");
        if (null !== $at) {
            StoreIdSsh::$onStat = static function (string $path) use ($case, $at, $isOff, $turn): void {
                if ($at === basename($path)) {
                    StoreIdSsh::$onStat = null;
                    $turn($isOff ? "$case-share" : "$case-local");
                }
            };
        }
    };
    StoreIdSsh::$before = $hook;
    $step();
    StoreIdSsh::$before = StoreIdSsh::$onStat = null;
};
/**
 * What is in the two ID files of a folder. '' for no file, and for the random
 * text that stays when the share is back before the file can be removed.
 */
$both = static function (string $folder) use ($work, $text): array {
    return preg_replace('/\A-[0-9a-f]{30}-\n\z/', '', [$text("$work/$folder"), $text("$work/$folder", '.fog-store-id.copy')]);
};
$times = [
    'goes just before the write' => [true, null],
    'goes just before the write, and is back after it' => [true, 0],
    'goes just after the write' => [false, 0]
];
$number = 0;
foreach ($times as $label => list($isOff, $isAgain)) {
    // The first file that is looked up after the write, for each step.
    $case = 'flap' . $number++;
    $store("$case-share", null);
    $store("$case-local", null);
    $copied("$work/$case-share", $id);
    $answer = '';
    $flap($case, '.fog-store-id', $isOff, null === $isAgain ? null : '.fog-store-id.copy', static function () use ($ssh, $work, $id, &$answer): void {
        $answer = StoreId::ensure($ssh, 7, "$work/path", $id);
    });
    $t->check("a repair, and the share $label: no ID in the local folder", ['', ''] === $both("$case-local") && $id !== $answer);
    $turn("$case-share");
    $t->check('and the next repair works', $id === StoreId::ensure($ssh, 7, "$work/path", $id) && [$id, $id] === $both("$case-share"));

    $case = 'flap' . $number++;
    $store("$case-share", null);
    $store("$case-local", null);
    $db->pdo->log = [];
    $flap($case, '.fog-store-id', $isOff, null === $isAgain ? null : '.fog-store-id', static function () use ($ssh, $work, &$answer): void {
        $answer = StoreId::ensure($ssh, 7, "$work/path");
    });
    if (null !== $isAgain) {
        $t->check("a first ID, and the share $label: none in the local folder, and none is stored", ['', ''] === $both("$case-local")
            && !StoreId::isId($answer) && [] === preg_grep('/^INSERT/', $db->pdo->log));
        $turn("$case-share");
        $new = StoreId::ensure($ssh, 7, "$work/path");
        $t->check('and the next one works', StoreId::isId($new) && $new === $text("$work/$case-share"));
    } else {
        // As a share that was off before the first pass: nobody can know it.
        $t->check("a first ID, and the share $label: the local folder is the store then", StoreId::isId($answer) && $answer === $both("$case-local")[0]
            && '' === $both("$case-share")[0]);
    }

    $case = 'flap' . $number++;
    $store("$case-share", $id);
    $store("$case-local", null);
    $flap($case, '.fog-store-id.copy', $isOff, null === $isAgain ? null : '.fog-store-id', static function () use ($ssh, $work, $id, &$answer): void {
        $answer = StoreId::copy($ssh, "$work/path", $id);
    });
    $t->check("the copy, and the share $label: none in the local folder", ['', ''] === $both("$case-local") && false === $answer);
    $turn("$case-share");
    $t->check('and the next copy works', StoreId::copy($ssh, "$work/path", $id) && [$id, $id] === $both("$case-share"));
}
// The share is off, and it comes back at each of the lookups after the new file
// is made. The store has all of its files, so each look at it is a good one.
foreach (['.fog-store-id.copy' => 'the copy', '.fog-store-id' => 'a first ID'] as $file => $label) {
    for ($after = 0; $after < 8; $after++) {
        $case = 'back' . $number++;
        $store("$case-share", $id);
        $copied("$work/$case-share", $id);
        $store("$case-local", null);
        $turn("$case-local");
        $left = $after;
        StoreIdSsh::$onStat = static function () use (&$left, $turn, $case, $work, $file): void {
            if (file_exists("$work/$case-local/$file") && 0 === $left--) {
                $turn("$case-share");
            }
        };
        '.fog-store-id' === $file ? StoreId::ensure($ssh, 7, "$work/path") : StoreId::copy($ssh, "$work/path", $id);
        StoreIdSsh::$onStat = null;
        // Nobody can know a local folder that is the path until the end, so it
        // can get a new ID. But never the one of the share, and never a copy.
        $have = $both("$case-local");
        $t->check("$label, and the share is back at lookup $after: the local folder has no ID of the store", $id !== $have[0] && '' === $have[1]);
        $t->check("$label, and the share is back at lookup $after: the store keeps its files", [$id, $id] === $both("$case-share"));
    }
}

// The share is back at each lookup of a first ID. The local folder has no ID
// file, or one with other text, which FOG replaces.
foreach ([null, 'text'] as $local) {
    for ($after = 0; $after < 12; $after++) {
        $case = 'first' . $number++;
        $store("$case-share", $id);
        $copied("$work/$case-share", $id);
        $store("$case-local", $local);
        $turn("$case-local");
        $left = $after;
        StoreIdSsh::$onStat = static function () use (&$left, $turn, $case): void {
            if (0 === $left--) {
                $turn("$case-share");
            }
        };
        StoreId::ensure($ssh, 7, "$work/path");
        StoreIdSsh::$onStat = null;
        $t->check('a first ID over ' . var_export($local, true) . ", and the share is back at lookup $after from the start: the store keeps its files", [$id, $id] === $both("$case-share"));
    }
}
// The local folder has other text. The share is back just before each call of a
// first ID, a read, a write and an open too. On the share is a store, or a link
// to a file that must stay as it is.
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdStepSsh());
$step = StoreId::connect($node);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $shared);
foreach (['text' => 'text', '40 bytes' => str_repeat('b', 40), '100 bytes' => str_repeat('b', 100)] as $label => $have) {
    foreach (['a store' => false, 'a link' => true] as $what => $isLink) {
        $bad = [];
        $isLast = false;
        for ($at = 0; !$isLast; $at++) {
            $case = 'step' . $number++;
            $store("$case-share", $isLink ? null : $id);
            $copied("$work/$case-share", $id);
            $isLink && symlink("$work/target", "$work/$case-share/.fog-store-id");
            $store("$case-local", $have);
            $turn("$case-local");
            StoreIdStepSsh::$left = $at;
            StoreIdStepSsh::$run = static function () use ($turn, $case): void {
                $turn("$case-share");
            };
            StoreId::ensure($step, 7, "$work/path");
            $isLast = null !== StoreIdStepSsh::$run;
            StoreIdStepSsh::$run = null;
            $stays = $isLink ? 'the text of another file' === file_get_contents("$work/target")
                : [$id, $id] === [$bytes("$work/$case-share"), $bytes("$work/$case-share", '.fog-store-id.copy')];
            if (!$stays || $id === $text("$work/$case-local")) {
                $bad[] = $at;
            }
            file_put_contents("$work/target", 'the text of another file');
        }
        $t->check("$label, and the share with $what is back before one of the $at calls: nothing on it changes: " . json_encode($bad), [] === $bad && $at > 20);
    }
}
$dir = $store('long', str_repeat("a line\n", 1000));
$copied($dir, str_repeat("a line\n", 1000));
$live = StoreId::ensure($step, 7, $dir);
StoreId::copied($step, $dir);
$t->check('a long file: no read asks for more than 33 bytes', StoreId::isId($live) && 33 === StoreIdStepSsh::longest());
// Two opens to read the text, and the third one to write.
$dir = $store('short', 'text');
StoreIdStepSsh::$short = 2;
StoreId::ensure($step, 7, $dir);
$t->check('the open file does not give its text: nothing is written', 1 === StoreIdShortFile::$opened && 0 === StoreIdShortFile::$writes
    && 'text' === $bytes($dir));
// The share is back at the first lookup, and it goes again at a later one. The
// path does not show the new file at that first lookup.
foreach (['.fog-store-id.copy', '.fog-store-id'] as $file) {
    for ($after = 1; $after < 8; $after++) {
        $case = 'twice' . $number++;
        $store("$case-share", '.fog-store-id' === $file ? null : $id);
        $copied("$work/$case-share", $id);
        $store("$case-local", null);
        $turn("$case-local");
        $count = 0;
        StoreIdSsh::$onStat = static function () use (&$count, $after, $turn, $case, $work, $file): void {
            if (file_exists("$work/$case-local/$file")) {
                if (0 === $count) {
                    $turn("$case-share");
                } elseif ($after === $count) {
                    $turn("$case-local");
                }
                $count++;
            }
        };
        '.fog-store-id' === $file ? StoreId::ensure($ssh, 7, "$work/path", $id) : StoreId::copy($ssh, "$work/path", $id);
        StoreIdSsh::$onStat = null;
        $have = $both("$case-local");
        $t->check("$file: the share is back at the first lookup, and it goes $after lookups later: the local folder has no ID of the store", $id !== $have[0] && '' === $have[1]);
    }
}

// ---- a write that stops in the middle -------------------------------------------
foreach (['.fog-store-id.copy' => 'the copy', '.fog-store-id' => 'the ID'] as $file => $label) {
    $dir = $store('stop' . $number++, '.fog-store-id' === $file ? null : $id);
    StoreIdSsh::$onStat = static function () use ($dir, $file): void {
        if ('' !== (string)@file_get_contents("$dir/$file")) {
            throw new \RuntimeException('stopped');
        }
    };
    $write = static function () use ($ssh, $dir, $file, $id) {
        return '.fog-store-id' === $file ? StoreId::ensure($ssh, 7, $dir) : StoreId::copy($ssh, $dir, $id);
    };
    $write();
    StoreIdSsh::$onStat = null;
    $first = (string)@file_get_contents("$dir/$file");
    $t->check("$label, and the write stops before its proof: the text in it is no ID", '' !== $first && !StoreId::isId($first)
        && ('.fog-store-id' === $file ? StoreId::NO_ID === StoreId::look($ssh, $dir) : null === StoreId::copied($ssh, $dir)));
    $write();
    $now = $text($dir, $file);
    $t->check("$label: the next write fills it", StoreId::isId($now) && ('.fog-store-id' === $file || $id === $now));
}

// The two writes of an ID, and each number of bytes that can reach the file. The
// old text is as near to an ID as it can be.
$random = '';
StoreIdSsh::$onStat = static function (string $path) use (&$random, $bytes, $work): void {
    $now = $bytes("$work/bytes");
    if ('' !== $now) {
        $random = $now;
        throw new \RuntimeException('stopped');
    }
};
StoreId::ensure($ssh, 7, $store('bytes', null));
StoreIdSsh::$onStat = null;
$t->check('the random text has 33 bytes: ' . json_encode($random), 33 === strlen($random));
foreach ([
    'an empty file' => '',
    'the first character is wrong' => 'g' . substr($id, 1),
    'the last character is wrong' => substr($id, 0, 31) . 'g',
    'a character in the middle is wrong' => substr($id, 0, 16) . "g" . substr($id, 17) . "\ntext",
    'an ID and one character' => $id . '0',
    'many characters of an ID' => str_repeat($id, 3)
] as $label => $have) {
    $bad = [];
    for ($i = 0; $i <= 33; $i++) {
        $states = ['random' => substr($random, 0, $i) . substr($have, $i)];
        if ($i < 32) {
            $states['ID'] = substr($other, 0, $i) . substr($random . substr($have, 33), $i);
        }
        foreach ($states as $which => $state) {
            $dir = $store('bytes' . $number++, $state);
            $live = StoreId::look($ssh, $dir);
            $new = StoreId::ensure($ssh, 7, $dir);
            if (!in_array($live, [StoreId::NO_ID, StoreId::OTHER], true) || !StoreId::isId($new) || $new !== $text($dir)) {
                $bad[] = "$which $i: $live";
            }
        }
    }
    $t->check("$label, and a write that stops after each byte: never an ID, and the next one fills it: " . json_encode($bad), [] === $bad);
}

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
$t->check('nor whether a file is gone', null !== $broken && null === StoreId::look($broken, "$work/nofile"));
$off = StoreId::connect($node);
$off->disconnect();
$t->check('the second side is off: nobody can tell', null === StoreId::isShared($ssh, $real, $off, $copy));
$t->check('the first side is off: nobody can tell', null === StoreId::isShared($off, $real, $second, $copy));
$t->check('a session that is off reads nothing', null === StoreId::look($off, $real));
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
StorePlaces::store(7, $dir, $id);
StorePlaces::remove(7, $dir);
$t->check('a storage node opens no session, reads nothing and writes nothing', null === StoreId::connect($node)
    && null === StoreId::look($ssh, $dir) && null === StoreId::ensure($ssh, 7, $dir) && '' === $text($dir)
    && null === StoreId::isShared($ssh, $real, $second, $copy) && [] === $db->pdo->log);
try {
    StorePlaces::places($id);
    $isRefused = false;
} catch (\LogicException $e) {
    $isRefused = true;
}
$t->check('a storage node gets no answer that reads as "nobody has it"', $isRefused);

$t->finish();
