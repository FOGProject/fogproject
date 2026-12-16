<?php
/**
 * The WinPE half of the boot file probe and of the node pick, on a real
 * database (#2914, part E1).
 *
 * THE RISK. A node may be sent to a client for the three files of WinPE
 * media only when the master probed exactly the media the menu uses and the
 * rows match the media's CURRENT hashes. So:
 *  - BootFileProbe::_wantedWinpe() wants the three names of a media that is
 *    COMPLETE and used by at least one pxeMenu entry, with winpeMedia's
 *    hashes and sizes, and nothing else; an unused media and an incomplete
 *    media are not wanted, so the probe's prune pass deletes their rows;
 *  - SiteBootFiles::pickWinpe() reads the rows through its real query, which
 *    joins winpeMedia: after the media changes the old rows stop matching,
 *    and the rows of another media are never read.
 * The real prune pass runs on the real wanted set (BootFileProbe::probe()
 * with its `wanted` seam left to the real method through reflection).
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/boot-file-probe-winpe-db.test.php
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
    echo "SKIP boot file probe WinPE: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('boot-file-probe-winpe-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;
use FOG\Net\SiteBootFiles;
use FOG\Service\BootFileProbe;

$t = new FogChecks();

// The tables, made by the shipped steps.
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` ('
    . '`ngmID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`ngmID`)'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `networkScopes` ('
    . '`nsID` int(10) unsigned NOT NULL AUTO_INCREMENT, '
    . '`nsName` varchar(64) NOT NULL, PRIMARY KEY (`nsID`)) ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `pxeMenu` (`pxeID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`pxeName` varchar(100) NOT NULL, PRIMARY KEY (`pxeID`)) ENGINE=InnoDB'
);
Schema::$namedFile = null;
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
foreach (['gh2892-site-boot-files', 'gh2914-winpe-media', 'gh2914-pxemenu-winpe'] as $want) {
    foreach (Schema::namedSteps() as $step) {
        if ($want === $step['id']) {
            $statements = $step['run']();
            foreach ($statements as $statement) {
                $exec($statement, $step['id'], $statements);
            }
        }
    }
}
$t->check('the tables exist', [] === $sink->errors);

$A = str_repeat('a', 64);
$B = str_repeat('b', 64);
$C = str_repeat('c', 64);
$D = str_repeat('d', 64);
$media = $pdo->prepare(
    'INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmBcdSHA256`, `wpmBcdSize`, '
    . '`wpmSdiSHA256`, `wpmSdiSize`, `wpmWimSHA256`, `wpmWimSize`) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
);
// 5: complete and used. 6: complete, not used. 7: used, wim hash empty.
// 8: used, wim size 0. 9: used, a hash that is not a SHA-256.
$media->execute([5, 'used', $A, 10, $B, 20, $C, 30]);
$media->execute([6, 'unused', $A, 10, $B, 20, $C, 30]);
$media->execute([7, 'empty-wim', $A, 10, $B, 20, '', 0]);
$media->execute([8, 'zero-size', $A, 10, $B, 20, $C, 0]);
$media->execute([9, 'bad-hash', 'xyz', 10, $B, 20, $C, 30]);
foreach ([5, 5, 7, 8, 9] as $i => $id) {
    $pdo->prepare('INSERT INTO `pxeMenu` (`pxeName`, `pxeWinpeID`) VALUES (?, ?)')
        ->execute(['entry' . $i, $id]);
}
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`) VALUES ('plain')");
$pdo->exec('INSERT INTO `nfsGroupMembers` (`ngmID`) VALUES (3), (4)');

// --- the wanted set -----------------------------------------------------
$wantedWinpe = new \ReflectionMethod(BootFileProbe::class, '_wantedWinpe');
$wantedWinpe->setAccessible(true);
$got = $wantedWinpe->invoke(null);
$t->check(
    'wanted: exactly the three files of the complete, used media, with its hashes and sizes',
    [
        'winpe/5/bcd' => ['sha' => $A, 'size' => 10],
        'winpe/5/boot.sdi' => ['sha' => $B, 'size' => 20],
        'winpe/5/boot.wim' => ['sha' => $C, 'size' => 30],
    ] === $got
);
$t->check('wanted: every name is a WinPE name', [] === array_filter(array_keys($got), function ($n) {
    return null === SiteBootFiles::winpeName($n);
}));

// --- the prune pass, on the real wanted set --------------------------------
$name = function (int $id, string $key) {
    return SiteBootFiles::winpeFileName($id, $key);
};
$hold = $pdo->prepare(
    'INSERT INTO `bootFileNodes` (`bfnNodeID`, `bfnName`, `bfnSHA256`, `bfnHttp`, '
    . '`bfnHttps`, `bfnTlsPin`, `bfnCheckedAt`) VALUES (?, ?, ?, 1, 1, ?, UTC_TIMESTAMP())'
);
$pin = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
foreach ([5 => [$A, $B, $C], 6 => [$A, $B, $C], 7 => [$A, $B, $C]] as $id => $shas) {
    foreach (['bcd', 'sdi', 'wim'] as $i => $key) {
        $hold->execute([3, $name($id, $key), $shas[$i], $pin]);
    }
}
$deleted = [];
$say = function (string $line) {
};
BootFileProbe::probe($say, [
    'switch' => function () {
        return true;
    },
    // The real wanted set of media, no kernel files.
    'wanted' => function () use ($wantedWinpe) {
        return $wantedWinpe->invoke(null);
    },
    'nodes' => function () {
        return [['id' => 3, 'ip' => '10.0.0.5', 'webroot' => '', 'enabled' => 1, 'serveHttps' => 0, 'tlsPin' => '']];
    },
    'isLocal' => function ($ip) {
        return false;
    },
    'ca' => function () {
        return '';
    },
    'fetch' => function ($url, $opts) {
        return ['status' => 404, 'sha' => '', 'etag' => '', 'error' => ''];
    },
    'delete' => function (int $node, string $name) use (&$deleted) {
        $deleted[] = $name;
    },
    'record' => function () {
    },
]);
$expect = [];
foreach ([6, 7] as $id) {
    foreach (['bcd', 'sdi', 'wim'] as $key) {
        $expect[] = $name($id, $key);
    }
}
sort($expect);
sort($deleted);
$t->check(
    'prune: the rows of the unused media 6 and the incomplete media 7 go, media 5 stays',
    $expect === $deleted
);

// --- pickWinpe's real query -------------------------------------------------
$node = new class {
    public function get($key)
    {
        return ['ip' => '10.0.0.5', 'isEnabled' => 1, 'serveHttps' => 1, 'tlsPin' => 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=', 'webroot' => ''][$key] ?? '';
    }

    public function getClientLoad()
    {
        return 0.0;
    }
};
$io = [
    'scope' => function ($ip) {
        return ['id' => 1, 'bootFiles' => 1];
    },
    'siteNodes' => function ($ip) use ($node) {
        return [3 => $node];
    },
    'isLocal' => function ($h) {
        return false;
    },
    'window' => function () {
        return 600;
    },
    'log' => function ($line) {
    },
];
$pickFor = function (int $id, string $scheme = 'http') use ($io) {
    return SiteBootFiles::pickWinpe('172.30.0.9', $scheme, $id, $io);
};
$t->check(
    'pick: media 5 is ready on node 3 over http',
    ['nodeID' => 3, 'base' => 'http://10.0.0.5/service/ipxe/'] === $pickFor(5)
);
$t->check(
    'pick: media 5 over https (the stored pin matches the node)',
    ['nodeID' => 3, 'base' => 'https://10.0.0.5/service/ipxe/'] === $pickFor(5, 'https')
);
$t->check('pick: media 6 matches its own rows (the stand-in delete removed none)', null !== $pickFor(6));
$t->check('pick: media 7 has an empty wim hash: no node', null === $pickFor(7));
$pdo->exec("DELETE FROM `bootFileNodes` WHERE `bfnName` LIKE 'winpe/6/%'");
$t->check('pick: no rows for media 6: no node, though media 5 rows exist', null === $pickFor(6));
// The media changes: the old rows hold the old hash and stop matching. Each
// of the three files, so each arm of the join is held.
foreach (['Bcd' => $A, 'Sdi' => $B, 'Wim' => $C] as $col => $good) {
    $pdo->exec("UPDATE `winpeMedia` SET `wpm{$col}SHA256` = '$D' WHERE `wpmID` = 5");
    $t->check("pick: after the $col hash changed, the held row is stale: no node", null === $pickFor(5));
    $pdo->exec("UPDATE `winpeMedia` SET `wpm{$col}SHA256` = '$good' WHERE `wpmID` = 5");
    $t->check("pick: the $col hash is back, the node is ready again", null !== $pickFor(5));
    // An edit in flight empties the hashes.
    $pdo->exec("UPDATE `winpeMedia` SET `wpm{$col}SHA256` = '' WHERE `wpmID` = 5");
    $t->check("pick: an empty $col media hash: no node", null === $pickFor(5));
    $pdo->exec("UPDATE `winpeMedia` SET `wpm{$col}SHA256` = '$good' WHERE `wpmID` = 5");
}
// One row gone.
$pdo->exec("DELETE FROM `bootFileNodes` WHERE `bfnName` = '" . $name(5, 'sdi') . "'");
$t->check('pick: one of three rows missing: no node', null === $pickFor(5));
// A row that is old by the database clock.
$pdo->exec(
    "INSERT INTO `bootFileNodes` (`bfnNodeID`, `bfnName`, `bfnSHA256`, `bfnHttp`, `bfnHttps`, `bfnTlsPin`, `bfnCheckedAt`) "
    . "VALUES (3, '" . $name(5, 'sdi') . "', '$B', 1, 1, '', UTC_TIMESTAMP() - INTERVAL 2 HOUR)"
);
$t->check('pick: one row older than the window: no node', null === $pickFor(5));

$t->finish();
