<?php
/**
 * WinPE boot media rows: when a row counts as complete, and when the hashes
 * are written (#2914).
 *
 * THE RISK. A later menu entry boots a row that is complete. If the hashes
 * were written before the files were in place, or if a failed upload left
 * them behind, a client would be sent to media that does not exist or is
 * half replaced. A row with empty hashes must never be taken as usable, and
 * a delete must not leave files with no row.
 *
 * WHAT THIS DRIVES. The real WinpeMedia model on a real database, and the
 * real page method that stores a set of files (WinpeManagement::_storeFiles),
 * with a fake SFTP session at its boundary (WinpeStore::useTransport). The
 * fake reads the row at the moment of every rename.
 *  - a new row is not complete; isComplete() needs three SHA-256 values and
 *    three sizes above zero;
 *  - during every rename of an upload the row still holds empty hashes, and
 *    only after the last rename does it hold the three hashes and sizes;
 *  - a failed rename (second file) leaves the row incomplete and no file;
 *  - an edit of one file replaces only that hash; a failed edit leaves the
 *    previous complete set, in the row and on the host;
 *  - a rollback that cannot restore empties the hashes, so the row is
 *    incomplete;
 *  - delete removes the folder first; a host that cannot remove it keeps the
 *    row;
 *  - the WIM imaging flag (#3029) is 0 on a new row, and a save sets and
 *    clears it without touching the hashes.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * FOG_TEST_SERIAL: holds a server-wide advisory lock (GET_LOCK) on a second
 * connection to prove a held lock refuses a store and a delete.
 *
 * Usage: php tests/winpe-media-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE media rows: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-media-db');
$pdo = namedDbOpen();
require_once __DIR__ . '/lib/winpe-fake-transport.php';

use FOG\Items\Schema;
use FOG\Items\WinpeMedia;
use FOG\Pages\WinpeManagement;
use FOG\Util\WinpeStore;

$t = new FogChecks();

// The table, made by the shipped step.
Schema::$namedFile = null;
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
foreach (Schema::namedSteps() as $step) {
    if (in_array($step['id'], ['gh2914-winpe-media', 'gh3029-winpe-wim-imaging'], true)) {
        FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $step['run']();
        foreach ($statements as $statement) {
            $exec($statement, $step['id'], $statements);
        }
    }
}
$t->check('the table exists', [] === $sink->errors && (bool)$pdo->query("SHOW TABLES LIKE 'winpeMedia'")->fetch());
// pxeMenu with the column and RESTRICT key of the menu entry step (#2914), so
// the delete checks below see what a real install has.
$pdo->exec(
    'CREATE TABLE `pxeMenu` (`pxeID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`pxeName` varchar(100) NOT NULL, PRIMARY KEY (`pxeID`)) ENGINE=InnoDB'
);
foreach (Schema::namedSteps() as $step) {
    if ('gh2914-pxemenu-winpe' === $step['id']) {
        $statements = $step['run']();
        foreach ($statements as $statement) {
            $exec($statement, $step['id'], $statements);
        }
    }
}
$t->check('the menu entry column exists', [] === $sink->errors);

$dir = sys_get_temp_dir() . '/winpe-media-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$make = static function (string $name, string $bytes) use ($dir): string {
    $path = $dir . '/' . $name;
    file_put_contents($path, $bytes);
    return $path;
};
$set1 = [
    'bcd' => $make('b1', 'regf' . str_repeat('a', 40)),
    'sdi' => $make('s1', '$SDI0001' . str_repeat('b', 40)),
    'wim' => $make('w1', "MSWIM\0\0\0" . str_repeat('c', 40)),
];
$set2 = [
    'wim' => $make('w2', "MSWIM\0\0\0" . str_repeat('d', 90)),
];
$sha = static function (string $path): string {
    return hash_file('sha256', $path);
};

$row = static function (int $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT * FROM `winpeMedia` WHERE `wpmID` = ?');
    $q->execute([$id]);
    $got = $q->fetch(\PDO::FETCH_ASSOC);
    return false === $got ? [] : $got;
};

// The store function of the page, driven for real. The page needs no
// constructor for it.
$page = (new \ReflectionClass(WinpeManagement::class))->newInstanceWithoutConstructor();
$store = new \ReflectionMethod(WinpeManagement::class, '_storeFiles');
if (PHP_VERSION_ID < 80100) {
    $store->setAccessible(true);
}
$fake = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake) {
    return $fake;
});
$runStore = static function (WinpeMedia $m, array $files) use ($page, $store): ?string {
    try {
        $store->invoke($page, $m, $files);
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return null;
};

// --- a new row is incomplete ---------------------------------------------------
$media = (new WinpeMedia())->set('name', 'lab pe')->set('description', 'd');
$media->save();
$id = (int)$media->get('id');
$t->check('the row is saved with an id', $id > 0);
$t->check('a new row is not complete', false === (new WinpeMedia($id))->isComplete());
$t->check('a new row has empty hashes in the table', '' === $row($id)['wpmBcdSHA256'] && '' === $row($id)['wpmWimSHA256']);

// --- hashes are written only after every rename --------------------------------
$seen = [];
$fake->onRename = static function ($from, $to) use ($row, $id, &$seen) {
    $r = $row($id);
    $seen[] = $r['wpmBcdSHA256'] . $r['wpmSdiSHA256'] . $r['wpmWimSHA256'];
};
$err = $runStore($media, $set1);
$t->check('the upload succeeds: ' . (string)$err, null === $err);
$t->check('there were renames to watch', count($seen) >= 3);
$t->check('during every rename the row held no hash', '' === implode('', $seen));
$r = $row($id);
$t->check(
    'after the last rename the row holds the three hashes and sizes',
    $sha($set1['bcd']) === $r['wpmBcdSHA256'] && $sha($set1['sdi']) === $r['wpmSdiSHA256']
    && $sha($set1['wim']) === $r['wpmWimSHA256']
    && (int)filesize($set1['bcd']) === (int)$r['wpmBcdSize']
    && (int)filesize($set1['sdi']) === (int)$r['wpmSdiSize']
    && (int)filesize($set1['wim']) === (int)$r['wpmWimSize']
);
$t->check('a reloaded row is complete', true === (new WinpeMedia($id))->isComplete());
$t->check('the session was closed', true === $fake->closed);
$base = WinpeStore::baseDir();
$t->check(
    'the three files sit at the fixed paths of the row id',
    [
        $base . '/winpe/' . $id . '/bcd',
        $base . '/winpe/' . $id . '/boot.sdi',
        $base . '/winpe/' . $id . '/boot.wim',
    ] === $fake->files()
);

// --- isComplete needs all six values ------------------------------------------
$probe = new WinpeMedia($id);
$t->check('a row with one empty hash is not complete', false === (clone $probe)->set('sdiSHA256', '')->isComplete());
$t->check('a row with one zero size is not complete', false === (clone $probe)->set('wimSize', 0)->isComplete());
$t->check('a row with a hash that is not 64 hex digits is not complete', false === (clone $probe)->set('bcdSHA256', str_repeat('g', 64))->isComplete());
$t->check('a row with a short hash is not complete', false === (clone $probe)->set('bcdSHA256', 'abc')->isComplete());

// --- an edit of one file replaces only that file --------------------------------
$fake->onRename = null;
$before = $row($id);
$m = new WinpeMedia($id);
$err = $runStore($m, $set2);
$t->check('the one-file edit succeeds: ' . (string)$err, null === $err);
$r = $row($id);
$t->check(
    'only the wim hash and size changed',
    $sha($set2['wim']) === $r['wpmWimSHA256'] && (int)filesize($set2['wim']) === (int)$r['wpmWimSize']
    && $before['wpmBcdSHA256'] === $r['wpmBcdSHA256'] && $before['wpmSdiSHA256'] === $r['wpmSdiSHA256']
);
$t->check(
    'the host holds the new wim and the old bcd, and no other file',
    $fake->content($base . '/winpe/' . $id . '/boot.wim') === file_get_contents($set2['wim'])
    && $fake->content($base . '/winpe/' . $id . '/bcd') === file_get_contents($set1['bcd'])
    && 3 === count($fake->files())
);

// --- a failed edit leaves the previous complete set -----------------------------
$goodRow = $row($id);
$goodFiles = $fake->snapshot();
$fake->failOn('rename', '/boot.wim.fogupload-', 'from');
$set3 = [
    'bcd' => $make('b3', 'regf' . str_repeat('e', 10)),
    'wim' => $make('w3', "MSWIM\0\0\0" . str_repeat('f', 10)),
];
$err = $runStore(new WinpeMedia($id), $set3);
$t->check('a failed edit reports an error', null !== $err);
$t->check('the row holds the previous hashes after the failed edit', $goodRow === $row($id));
$t->check('the host holds the previous files after the failed edit', $goodFiles === $fake->snapshot());
$t->check('the row is still complete after the failed edit', true === (new WinpeMedia($id))->isComplete());

// --- an edit: the row holds no hash while the folder is swapped ------------------
$fake4 = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake4) {
    return $fake4;
});
$m4 = (new WinpeMedia())->set('name', 'edit atomic');
$m4->save();
$id4 = (int)$m4->get('id');
$t->check('the edit-test row starts complete', null === $runStore($m4, $set1) && true === (new WinpeMedia($id4))->isComplete());
$start4 = $row($id4);
$seenEdit = [];
$fake4->onRename = static function ($from, $to) use ($row, $id4, &$seenEdit) {
    $r = $row($id4);
    $seenEdit[] = $r['wpmBcdSHA256'] . $r['wpmSdiSHA256'] . $r['wpmWimSHA256']
        . $r['wpmBcdSize'] . $r['wpmWimSize'];
};
$set4 = [
    'bcd' => $make('b4', 'regf' . str_repeat('1', 12)),
    'wim' => $make('w4', "MSWIM\0\0\0" . str_repeat('2', 12)),
];
$err = $runStore(new WinpeMedia($id4), $set4);
$t->check('a two-file edit succeeds: ' . (string)$err, null === $err);
$t->check('an edit renames files', count($seenEdit) >= 4);
$t->check(
    'during every rename of an edit the row held no hash and no size',
    '' === str_replace('0', '', implode('', $seenEdit))
);
$r4 = $row($id4);
$t->check(
    'after a partial edit the row holds the new bcd and wim and the old sdi',
    $sha($set4['bcd']) === $r4['wpmBcdSHA256'] && $sha($set4['wim']) === $r4['wpmWimSHA256']
    && $start4['wpmSdiSHA256'] === $r4['wpmSdiSHA256'] && (int)$start4['wpmSdiSize'] === (int)$r4['wpmSdiSize']
    && true === (new WinpeMedia($id4))->isComplete()
);
// A failed partial edit: the rollback restores the files and the old values.
$before4 = $row($id4);
$files4 = $fake4->snapshot();
$fake4->onRename = null;
$fake4->failOn('rename', '/boot.wim.fogupload-', 'from');
$err = $runStore(new WinpeMedia($id4), ['bcd' => $set1['bcd'], 'wim' => $set1['wim']]);
$t->check('a failed partial edit reports an error', null !== $err);
$t->check('a failed partial edit restores the previous hashes and sizes', $before4 === $row($id4));
$t->check('a failed partial edit restores the previous files', $files4 === $fake4->snapshot());
// A failure before the swap leaves the row alone.
$fake5 = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake5) {
    return $fake5;
});
$m5 = (new WinpeMedia())->set('name', 'edit early');
$m5->save();
$id5 = (int)$m5->get('id');
$runStore($m5, $set1);
$before5 = $row($id5);
$fake5->failOn('put', '.fogupload-');
$err = $runStore(new WinpeMedia($id5), $set4);
$t->check('an edit that fails during upload reports an error', null !== $err);
$t->check('an edit that fails during upload keeps the hashes', $before5 === $row($id5));

// --- the WIM imaging flag saves (#3029) ------------------------------------------
$t->check('a new row is not flagged for WIM imaging', '0' === (string)$row($id5)['wpmWimImaging']);
$flag = new WinpeMedia($id5);
$flag->set('wimImaging', 1);
$t->check('a save of the flag succeeds', false !== $flag->save());
$t->check('the flag is stored', '1' === (string)$row($id5)['wpmWimImaging']);
$t->check('a reload reads the flag', 1 === (int)(new WinpeMedia($id5))->get('wimImaging'));
$t->check('the flag save keeps the hashes', $before5['wpmWimSHA256'] === $row($id5)['wpmWimSHA256']);
$unflag = new WinpeMedia($id5);
$unflag->set('wimImaging', 0);
$unflag->save();
$t->check('a save clears the flag', '0' === (string)$row($id5)['wpmWimImaging']);
$flagNew = (new WinpeMedia())->set('name', 'flagged at create')->set('wimImaging', 1);
$flagNew->save();
$t->check('a new row saved with the flag stores it', '1' === (string)$row((int)$flagNew->get('id'))['wpmWimImaging']);

// --- save() never writes the hash columns back ------------------------------------
$stale = new WinpeMedia($id4);
$other = new WinpeMedia($id4);
$other->recordFiles([
    'bcd' => [str_repeat('a', 64), 11],
    'sdi' => [str_repeat('b', 64), 22],
    'wim' => [str_repeat('c', 64), 33],
]);
$t->check('writeFiles from another instance succeeds', true === $other->writeFiles());
// The stale object holds changed hash values of its own (as after
// recordFiles()), then saves a name change.
$stale->recordFiles([
    'bcd' => [str_repeat('d', 64), 1],
    'sdi' => [str_repeat('d', 64), 1],
    'wim' => [str_repeat('d', 64), 1],
]);
$stale->set('name', 'renamed while stale');
$stale->save();
$r6 = $row($id4);
$t->check(
    'save() of a stale object keeps the hashes another writer stored',
    str_repeat('a', 64) === $r6['wpmBcdSHA256'] && str_repeat('b', 64) === $r6['wpmSdiSHA256']
    && str_repeat('c', 64) === $r6['wpmWimSHA256'] && 33 === (int)$r6['wpmWimSize']
);
$t->check('the name change was saved', 'renamed while stale' === $r6['wpmName']);

// --- a new row whose second rename fails ----------------------------------------
$fake2 = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake2) {
    return $fake2;
});
$fake2->failOn('rename', '/boot.sdi.fogupload-', 'from');
$m2 = (new WinpeMedia())->set('name', 'failing');
$m2->save();
$id2 = (int)$m2->get('id');
$err = $runStore($m2, $set1);
$t->check('a failed new upload reports an error', null !== $err);
$t->check('a failed new upload leaves empty hashes', '' === $row($id2)['wpmBcdSHA256'] && '' === $row($id2)['wpmWimSHA256']);
$t->check('a failed new upload leaves the row incomplete', false === (new WinpeMedia($id2))->isComplete());
$t->check('a failed new upload leaves no file on the host', [] === $fake2->files());

// --- a rollback that cannot restore empties the hashes ---------------------------
$fake3 = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fake3) {
    return $fake3;
});
$m3 = (new WinpeMedia())->set('name', 'rollback');
$m3->save();
$id3 = (int)$m3->get('id');
$t->check('the third row starts complete after a good upload', null === $runStore($m3, $set1) && true === (new WinpeMedia($id3))->isComplete());
$fake3->failOn('rename', '/boot.wim.fogupload-', 'from');
$fake3->failOn('rename', '.fogold-', 'from');
$err = $runStore(new WinpeMedia($id3), $set3);
$t->check('a failed rollback reports an error that names the incomplete media', null !== $err && false !== stripos($err, 'incomplete'));
$t->check('a failed rollback empties the hashes', '' === $row($id3)['wpmBcdSHA256'] && '' === $row($id3)['wpmSdiSHA256'] && '' === $row($id3)['wpmWimSHA256']);
$t->check('a failed rollback leaves the row incomplete', false === (new WinpeMedia($id3))->isComplete());

// --- one change at a time: a held lock refuses a store and a delete ------------
$fakeL = new WinpeFakeTransport();
WinpeStore::install($fakeL, $base, $id, $set1);
WinpeStore::useTransport(static function () use ($fakeL) {
    return $fakeL;
});
// Another request's change in progress: a second connection holds the lock.
$other = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
WinpeMedia::$lockSeconds = 0;
$lockName = (new WinpeMedia($id))->lockName();
$t->check('the lock name carries the database', false !== strpos($lockName, '.fog_named_' . getmypid() . '.'));
$lockQ = static function (string $fn) use ($other, $lockName) {
    $q = $other->prepare('SELECT ' . $fn . '(?' . ('GET_LOCK' === $fn ? ', 0' : '') . ')');
    $q->execute([$lockName]);
    return $q->fetchColumn();
};
$held = $lockQ('GET_LOCK');
$t->check('the second connection holds the media lock', '1' === (string)$held);
$beforeLocked = $row($id);
$filesLocked = $fakeL->files();
$renamesLocked = 0;
$fakeL->onRename = static function () use (&$renamesLocked) {
    $renamesLocked++;
};
$err = $runStore(new WinpeMedia($id), $set2);
$t->check('a store while another change holds the lock is refused: ' . (string)$err, null !== $err && false !== stripos($err, 'in progress'));
$t->check('a refused store renames nothing', 0 === $renamesLocked);
$t->check('a refused store leaves the row as it was', $beforeLocked === $row($id));
$t->check('a refused store leaves the files as they were', $filesLocked === $fakeL->files());
$t->check('a delete while another change holds the lock keeps the row', false === (new WinpeMedia($id))->destroy() && [] !== $row($id));
$t->check('a refused delete keeps the files', $filesLocked === $fakeL->files());
$lockQ('RELEASE_LOCK');
$fakeL->onRename = null;
$t->check('a store releases the lock it took', null === $runStore(new WinpeMedia($id), $set2)
    && '1' === (string)$lockQ('IS_FREE_LOCK'));
$other = null;
WinpeMedia::$lockSeconds = 5;

// --- delete: refused while a menu entry uses the media -------------------------
$opened = 0;
WinpeStore::useTransport(static function () use ($fake, &$opened) {
    $opened++;
    return $fake;
});
$pdo->exec("INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeWinpeID`) VALUES (1, 'pe entry', $id)");
$filesBeforeUse = $fake->files();
$usedMsg = null;
$usedClass = null;
try {
    (new WinpeMedia($id))->destroy();
} catch (\Throwable $e) {
    $usedMsg = $e->getMessage();
    $usedClass = get_class($e);
}
$t->check(
    'a delete of media a menu entry uses is refused with the entry named: ' . (string)$usedMsg,
    \InvalidArgumentException::class === $usedClass
    && false !== strpos((string)$usedMsg, 'pe entry')
    && false !== strpos((string)$usedMsg, 'Change or delete that entry first')
);
$t->check('the refused delete keeps the row', [] !== $row($id));
$t->check('the refused delete opens no session and touches no file', $filesBeforeUse === $fake->files() && 0 === $opened);
$t->check(
    'the menu entry keeps its media id',
    (string)$id === (string)$pdo->query('SELECT `pxeWinpeID` FROM `pxeMenu` WHERE `pxeID` = 1')->fetchColumn()
);
$t->check('the refused delete released the lock', '1' === (string)$lockQ('IS_FREE_LOCK'));
$pdo->exec('UPDATE `pxeMenu` SET `pxeWinpeID` = NULL WHERE `pxeID` = 1');
$t->check('the entry now names none', [] === (new WinpeMedia($id))->menuEntryNames());

// --- delete: the folder first --------------------------------------------------
$fake->failOn('removeTree', '/winpe/' . $id);
$kept = (new WinpeMedia($id))->destroy();
$t->check('a host that cannot remove the folder keeps the row', false === $kept && [] !== $row($id));
$t->check('the files are still on the host', 3 === count($fake->files()));
$ok = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($ok) {
    return $ok;
});
$t->check('a session that cannot open keeps the row', (function () use ($id, $row) {
    WinpeStore::useTransport(static function () {
        throw new \Exception('no ssh');
    });
    $r = (new WinpeMedia($id))->destroy();
    return false === $r && [] !== $row($id);
})());
WinpeStore::useTransport(static function () use ($fake) {
    return $fake;
});
$fakeClean = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fakeClean) {
    return $fakeClean;
});
WinpeStore::install($fakeClean, $base, $id, $set1);
// A row delete that fails after the folder is gone leaves an incomplete row.
// A trigger makes the DELETE fail; the folder removal before it succeeds.
$pdo->exec(
    "CREATE TRIGGER `winpe_no_delete` BEFORE DELETE ON `winpeMedia` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test: delete refused'"
);
$fakeRowFail = new WinpeFakeTransport();
WinpeStore::install($fakeRowFail, $base, $id, $set1);
WinpeStore::useTransport(static function () use ($fakeRowFail) {
    return $fakeRowFail;
});
$t->check('the row is complete before the failed delete', true === (new WinpeMedia($id))->isComplete());
try {
    (new WinpeMedia($id))->destroy();
} catch (\Throwable $e) {
    // The failed DELETE may throw or return false; either is a kept row.
}
$t->check('a failed row delete keeps the row', [] !== $row($id));
$t->check('a failed row delete after the folder is gone leaves the row incomplete', false === (new WinpeMedia($id))->isComplete());
$pdo->exec('DROP TRIGGER `winpe_no_delete`');
WinpeStore::install($fakeClean, $base, $id, $set1);
WinpeStore::useTransport(static function () use ($fakeClean) {
    return $fakeClean;
});

// The edit page's object, loaded before the delete.
$stale = new WinpeMedia($id);
$gone = (new WinpeMedia($id))->destroy();
$t->check('a delete with a working host removes the row', false !== $gone && [] === $row($id));
$t->check('a delete removes the folder from the host', [] === $fakeClean->files());
$t->check('a delete closed its session', true === $fakeClean->closed);
$t->check('a delete released the lock', '1' === (string)$lockQ('IS_FREE_LOCK'));

// --- a store that runs after a delete puts nothing back ------------------------
// The edit page loaded the row; a delete then won the lock and removed it.
$fakeAfter = new WinpeFakeTransport();
WinpeStore::useTransport(static function () use ($fakeAfter) {
    return $fakeAfter;
});
$err = $runStore($stale, $set1);
$t->check('a store after a delete is refused: ' . (string)$err, null !== $err && false !== stripos($err, 'deleted'));
$t->check('a store after a delete writes no file', [] === $fakeAfter->files() && [] === $fakeAfter->dirs());

WinpeStore::useTransport(null);
$t->finish();
