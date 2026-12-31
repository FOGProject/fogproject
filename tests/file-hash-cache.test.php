<?php
/**
 * FileHashCache hashes a file once and reads it again only when it changed (#2429).
 *
 * Runs the REAL FileHashCache against real files. Only the table is stood in
 * for, by an in-memory FileHashManager (tests/lib/file-hash-fakes.php); the
 * SQL itself is run by tests/image-integrity-db.test.php.
 *
 *  - an unchanged file is hashed once: the second call reads the cache;
 *  - a changed mtime, a changed size, a changed ctime or $force hashes it
 *    again;
 *  - a row is keyed by the normalized path text of the replicator;
 *  - forget() deletes a row;
 *  - a file younger than 60 seconds is still being written: null, no row;
 *  - a missing path and a directory give null;
 *  - lookup() answers from the table and never opens the file.
 *
 * Usage: php tests/file-hash-cache.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/file-hash-fakes.php';

FileHashFakes::install();
FogTestHarness::boot('file-hash-cache');

use FOG\Service\FileHashCache;

$work = sys_get_temp_dir() . '/fog-fhc-' . getmypid();
if (!mkdir($work, 0777, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
register_shutdown_function(function () use ($work) {
    foreach (glob($work . '/*') ?: [] as $f) {
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($work);
});

$t = new FogChecks();
$file = $work . '/a.img';
$body = str_repeat('0123456789abcdef', 4096);
file_put_contents($file, $body);
$old = time() - 3600;
touch($file, $old);
$want = hash('sha256', $body);

// ---------------------------------------------------------------------------
// Hashed once, then served from the table.
// ---------------------------------------------------------------------------
$first = FileHashCache::hashFor(7, $file);
$t->check(
    'first call hashes the file: size, mtime and the whole-file sha256',
    is_array($first)
        && $first['sha256'] === $want
        && $first['size'] === strlen($body)
        && $first['mtime'] === $old
);
$t->check('the first call stored one row', 1 === FileHashFakes::$stores);
$second = FileHashCache::hashFor(7, $file);
$t->check(
    'second call on the same size and mtime reads the table, not the file',
    $second === $first && 1 === FileHashFakes::$stores
);
// R5b: a file replaced with the same size and the same mtime still changes its
// ctime, and the ctime is part of the freshness test. The ctime has a one
// second granularity and the file was made in this second, so the test moves
// the STORED ctime back, which is what a later replacement looks like.
$key = FileHashFakes::key(7, $file);
FileHashFakes::$rows[$key]['ctime'] -= 10;
file_put_contents($file, strrev($body));
touch($file, $old);
$r = FileHashCache::hashFor(7, $file);
$t->check(
    'same size, same mtime, other ctime: the file is hashed again (R5b)',
    2 === FileHashFakes::$stores
        && $r['sha256'] === hash('sha256', strrev($body))
        && $r['ctime'] === filectime($file)
);
$t->check(
    'size, mtime and ctime all match: the cached hash is returned',
    FileHashCache::hashFor(7, $file) === $r && 2 === FileHashFakes::$stores
);
$t->check(
    'force hashes the bytes again and stores the new hash',
    FileHashCache::hashFor(7, $file, true)['sha256'] === hash('sha256', strrev($body))
        && 3 === FileHashFakes::$stores
);

// ---------------------------------------------------------------------------
// A change of mtime or size reads the file again.
// ---------------------------------------------------------------------------
touch($file, $old - 100);
$r = FileHashCache::hashFor(7, $file);
$t->check(
    'a changed mtime hashes the file again',
    4 === FileHashFakes::$stores && $r['mtime'] === $old - 100
);
file_put_contents($file, $body . 'more');
touch($file, $old - 100);
$r = FileHashCache::hashFor(7, $file);
$t->check(
    'a changed size hashes the file again',
    5 === FileHashFakes::$stores
        && $r['size'] === strlen($body) + 4
        && $r['sha256'] === hash('sha256', $body . 'more')
);

// ---------------------------------------------------------------------------
// R3: the row is keyed by the path text the replicator builds, not by the
// real path the file is read from. Both go through normalizePath().
// ---------------------------------------------------------------------------
$t->check(
    'normalizePath collapses a run of slashes and strips a trailing slash',
    '/images/a/b' === FileHashCache::normalizePath('/images//a///b/')
        && '/' === FileHashCache::normalizePath('//')
);
$before = FileHashFakes::$stores;
$r = FileHashCache::hashFor(9, $file, false, '/images//dev/a.img');
$t->check(
    'a row stored with a key path is found by the normalized key text',
    $before + 1 === FileHashFakes::$stores
        && null !== $r
        && $r === FileHashCache::lookup(9, '/images/dev/a.img')
        && null === FileHashCache::lookup(9, $file)
);

// ---------------------------------------------------------------------------
// R5a: forget() drops the row of a file.
// ---------------------------------------------------------------------------
FileHashCache::forget(9, '/images/dev//a.img/');
$t->check(
    'forget() deletes the row, whatever the slashes of the text',
    null === FileHashCache::lookup(9, '/images/dev/a.img')
        && null !== FileHashCache::lookup(7, $file)
);

// ---------------------------------------------------------------------------
// One row for each node and path.
// ---------------------------------------------------------------------------
$before = FileHashFakes::$stores;
FileHashCache::hashFor(8, $file);
$t->check(
    'another node has its own row for the same path',
    $before + 1 === FileHashFakes::$stores
        && null !== FileHashCache::lookup(8, $file)
        && null !== FileHashCache::lookup(7, $file)
);

// ---------------------------------------------------------------------------
// Not hashed.
// ---------------------------------------------------------------------------
$young = $work . '/young.img';
file_put_contents($young, 'being written');
$before = FileHashFakes::$stores;
$t->check(
    'a file younger than 60 seconds is skipped, and no row is stored',
    null === FileHashCache::hashFor(7, $young)
        && $before === FileHashFakes::$stores
        && null === FileHashCache::lookup(7, $young)
);
$t->check(
    'a missing path gives null',
    null === FileHashCache::hashFor(7, $work . '/nope.img')
);
mkdir($work . '/dir');
$t->check(
    'a directory gives null',
    null === FileHashCache::hashFor(7, $work . '/dir')
);

// ---------------------------------------------------------------------------
// The server ended the connection during a long read (#3128): the row is
// stored on a new connection. Any other fault goes to the caller.
// ---------------------------------------------------------------------------
$db = new class {
    public $links = 0;
    public function link()
    {
        $this->links++;
    }
};
FogTestHarness::setStatic('FOGBase', 'DB', $db);
$fault = static function (int $code): \PDOException {
    $e = new \PDOException('fault');
    $e->errorInfo = ['HY000', $code, 'fault'];
    return $e;
};
$stores = FileHashFakes::$stores;
FileHashFakes::$fault = $fault(2006);
$r = FileHashCache::hashFor(7, $file, true);
$t->check(
    'a lost connection: a new one is made and the row is stored',
    1 === $db->links && $stores + 1 === FileHashFakes::$stores && FileHashCache::lookup(7, $file) === $r
);
FileHashFakes::$fault = $fault(1213);
try {
    FileHashCache::hashFor(7, $file, true);
    $got = 'nothing thrown';
} catch (\PDOException $e) {
    $got = $e->errorInfo[1];
}
$t->check('another fault is thrown, with no new connection', 1213 === $got && 1 === $db->links);

// ---------------------------------------------------------------------------
// lookup() does no I/O on the file.
// ---------------------------------------------------------------------------
$row = FileHashCache::lookup(7, $file);
unlink($file);
$t->check(
    'lookup() answers from the table after the file is gone',
    is_array($row) && FileHashCache::lookup(7, $file) === $row
);
$t->check(
    'lookup() of a path never hashed is null',
    null === FileHashCache::lookup(7, $work . '/never.img')
);

$t->finish();
