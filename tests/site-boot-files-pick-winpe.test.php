<?php
/**
 * SiteBootFiles::pickWinpe(): the site node that serves the three files of
 * one WinPE media to one client (#2914, part E1).
 *
 * THE RISK. The client loads boot.wim and its two companions from the node,
 * so a node may be named only when the master proved all three files with
 * the media's CURRENT hashes, for the scheme of the boot. The rules are
 * pick()'s own helpers (usability, pin, age, freshness): this test drives
 * the real pickWinpe() on the seams `scope`, `siteNodes`, `heldWinpe`,
 * `window`, `isLocal`, `load` and `log`. The groups:
 *  - all three files proven: the node is named, over http and https;
 *  - two of three, one missing row, a row of another media;
 *  - a stale hash (the media was edited), an empty hash (an edit in flight);
 *  - the scheme flag, the pin, an old row;
 *  - the switch, a bad scheme, a bad id, a throwing seam;
 *  - two nodes: the lowest load wins.
 *
 * Usage: php tests/site-boot-files-pick-winpe.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Net\SiteBootFiles;

FogTestHarness::boot('site-boot-files-pick-winpe');
$t = new FogChecks();

const SBW_PIN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
const SBW_SHA = 'aaaa111122223333444455556666777788889999aaaabbbbccccddddeeeeffff';
const SBW_OTHER = 'bbbb111122223333444455556666777788889999aaaabbbbccccddddeeeeffff';

$node = function (array $f = []) {
    $f += ['ip' => '10.0.0.5', 'isEnabled' => 1, 'serveHttps' => 1, 'tlsPin' => SBW_PIN, 'webroot' => '/fog', 'load' => 0.0];
    return new class($f) {
        private $_f;

        public function __construct(array $f)
        {
            $this->_f = $f;
        }

        public function get($key)
        {
            return $this->_f[$key] ?? '';
        }

        public function getClientLoad()
        {
            return $this->_f['load'];
        }
    };
};

/** One heldWinpe() row: a file of media 5 on a node. */
$row = function (int $nodeID, string $key, array $f = [], int $media = 5) {
    return $f + [
        'node' => $nodeID,
        'name' => SiteBootFiles::winpeFileName($media, $key),
        'sha' => SBW_SHA,
        'master' => SBW_SHA,
        'http' => 1,
        'https' => 1,
        'pin' => SBW_PIN,
        'age' => 10,
    ];
};
$all = function (int $id, array $f = []) use ($row) {
    return [$row($id, 'bcd', $f), $row($id, 'sdi', $f), $row($id, 'wim', $f)];
};

/** The held reads, behind methods so a reset is not folded into a constant. */
$trace = new class {
    private $_reads = [];

    public function add(array $ids, int $id): void
    {
        $this->_reads[] = [$ids, $id];
    }

    public function reset(): void
    {
        $this->_reads = [];
    }

    public function all(): array
    {
        return $this->_reads;
    }
};
$pick = function (string $scheme, array $nodes, array $rows, array $over = [], int $media = 5) use ($trace) {
    $io = $over + [
        'scope' => function (string $ip): array {
            return ['id' => 1, 'bootFiles' => 1];
        },
        'siteNodes' => function (string $ip) use ($nodes): array {
            return $nodes;
        },
        // The seam does the join the query does: only the rows of this media.
        'heldWinpe' => function (array $ids, int $id) use ($rows, $trace): array {
            $trace->add($ids, $id);
            return array_values(array_filter($rows, function ($r) use ($ids, $id) {
                return in_array($r['node'], $ids, true)
                    && 0 === strpos($r['name'], 'winpe/' . $id . '/');
            }));
        },
        'window' => function (): int {
            return 100;
        },
        'isLocal' => function (string $host): bool {
            return false;
        },
        'load' => function ($n): float {
            return (float)$n->getClientLoad();
        },
        'log' => function (string $line): void {
        },
    ];
    return SiteBootFiles::pickWinpe('172.30.0.9', $scheme, $media, $io);
};

// --- all three proven ------------------------------------------------------
$t->check(
    'http: three proven files give the http base',
    ['nodeID' => 3, 'base' => 'http://10.0.0.5/fog/service/ipxe/'] === $pick('http', [3 => $node()], $all(3))
);
$t->check(
    'https: three proven files give the https base',
    ['nodeID' => 3, 'base' => 'https://10.0.0.5/fog/service/ipxe/'] === $pick('https', [3 => $node()], $all(3))
);
$trace->reset();
$pick('http', [3 => $node()], $all(3));
$t->check('the held read gets the candidate ids and the media id', [[[3], 5]] === $trace->all());

// --- not all three ---------------------------------------------------------
$t->check('two of three files: no node', null === $pick('http', [3 => $node()], [$row(3, 'bcd'), $row(3, 'sdi')]));
foreach (['bcd', 'sdi', 'wim'] as $missing) {
    $rows = array_values(array_filter($all(3), function ($r) use ($missing) {
        return $r['name'] !== SiteBootFiles::winpeFileName(5, $missing);
    }));
    $t->check("missing row for $missing: no node", null === $pick('http', [3 => $node()], $rows));
}
$t->check('no rows at all: no node', null === $pick('http', [3 => $node()], []));
$t->check(
    'rows of another media do not count',
    null === $pick('http', [3 => $node()], [$row(3, 'bcd', [], 6), $row(3, 'sdi', [], 6), $row(3, 'wim', [], 6)])
);

// --- the hashes ------------------------------------------------------------
foreach (['bcd', 'sdi', 'wim'] as $key) {
    $rows = $all(3);
    foreach ($rows as $i => $r) {
        if ($r['name'] === SiteBootFiles::winpeFileName(5, $key)) {
            $rows[$i]['master'] = SBW_OTHER;
        }
    }
    $t->check("stale hash on $key (the media changed): no node", null === $pick('http', [3 => $node()], $rows));
    $rows = $all(3);
    foreach ($rows as $i => $r) {
        if ($r['name'] === SiteBootFiles::winpeFileName(5, $key)) {
            $rows[$i]['master'] = '';
        }
    }
    $t->check("empty master hash on $key (an edit in flight): no node", null === $pick('http', [3 => $node()], $rows));
}
$empty = $all(3);
$empty[0]['sha'] = '';
$empty[0]['master'] = '';
$t->check('an empty hash on both sides never matches', null === $pick('http', [3 => $node()], $empty));

// --- the scheme flag, the pin, the age -------------------------------------
$t->check('http flag only: an https boot gets no node', null === $pick('https', [3 => $node()], $all(3, ['https' => 0])));
$t->check('https flag only: an http boot gets no node', null === $pick('http', [3 => $node()], $all(3, ['http' => 0])));
$t->check('pin mismatch on https: no node', null === $pick('https', [3 => $node()], $all(3, ['pin' => 'x' . SBW_PIN])));
$t->check('pin mismatch on http does not matter', null !== $pick('http', [3 => $node()], $all(3, ['pin' => ''])));
$t->check('an old row (age past the window): no node', null === $pick('http', [3 => $node()], $all(3, ['age' => 101])));
$t->check('a row at the window edge counts', null !== $pick('http', [3 => $node()], $all(3, ['age' => 100])));
$t->check('a row never checked (age null): no node', null === $pick('http', [3 => $node()], $all(3, ['age' => null])));
$oneOld = $all(3);
$oneOld[1]['age'] = 500;
$t->check('one old row of three: no node', null === $pick('http', [3 => $node()], $oneOld));

// --- the switch, the node, the arguments -----------------------------------
$t->check('switch off: no node', null === $pick('http', [3 => $node()], $all(3), ['scope' => function ($ip) {
    return ['id' => 1, 'bootFiles' => 0];
}]));
$t->check('a node that is not enabled: no node', null === $pick('http', [3 => $node(['isEnabled' => 0])], $all(3)));
$t->check('a local node: no node', null === $pick('http', [3 => $node()], $all(3), ['isLocal' => function ($h) {
    return true;
}]));
$t->check('a bad scheme: no node', null === $pick('ftp', [3 => $node()], $all(3)));
$t->check('media id 0: no node', null === $pick('http', [3 => $node()], $all(3), [], 0));
$t->check('media id too big: no node', null === $pick('http', [3 => $node()], $all(3), [], 2147483648));
$logged = [];
$t->check(
    'a throwing seam: no node and one log line',
    null === $pick('http', [3 => $node()], $all(3), [
        'heldWinpe' => function () {
            throw new \RuntimeException('A database read failed');
        },
        'log' => function (string $line) use (&$logged) {
            $logged[] = $line;
        },
    ]) && 1 === count($logged)
);

// --- two nodes ---------------------------------------------------------------
$two = [3 => $node(['load' => 5.0]), 4 => $node(['ip' => '10.0.0.6', 'load' => 1.0])];
$rows = array_merge($all(3), $all(4));
$r = $pick('http', $two, $rows);
$t->check('two ready nodes: the lowest load wins', 4 === ($r['nodeID'] ?? 0));
$r = $pick('http', $two, array_merge($all(3), [$row(4, 'bcd')]));
$t->check('the lighter node holds only one file: the other node wins', 3 === ($r['nodeID'] ?? 0));

$t->finish();
