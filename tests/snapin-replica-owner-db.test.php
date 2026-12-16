<?php
/**
 * Snapin::replicaOwner() finds another snapin that names a replicated file (#2926).
 *
 * The replication rule: pushing snapin S's file f from a source group to a
 * target node is refused when another snapin S' names f, is on the target
 * node's group (or on a group with a node at the same address and snapin
 * path), and takes f from somewhere other than this push. The cases:
 *
 *  - the issue: S primary P in {P,T}, S' primary T, other hash: S';
 *  - S' primary P (the source): none;
 *  - equal non-empty hashes: none; S' hash empty: S';
 *  - S' only on a group H whose node has the target's address and path: S';
 *  - S' with no group row, lowest group T: S';
 *  - another file name, and S itself: none;
 *  - a third source: S' primary Q and also on T: S';
 *  - node pass: S' on the source group: none; S' only on an aliasing group: S';
 *  - no sgaPrimary row: the lowest associated group is the primary;
 *  - a failed read (the association table is gone) throws.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-replica-owner-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin replica owner DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('replicaowner');
$t = new FogChecks();

const RO_IP = '10.9.0.2';
const RO_PATH = 'opt/fog/snapins';

/**
 * Empty the tables, then add groups 1 (P), 2 (T), 3 (Q) and 4 (H), each with a
 * node. T's node and H's node share an address and a snapin path.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function roSeed(\PDO $pdo)
{
    foreach (['snapins', 'snapinGroupAssoc', 'nfsGroups', 'nfsGroupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $nodes = [1 => ['10.9.0.1', 'a'], 2 => [RO_IP, '/opt/fog/snapins/'], 3 => ['10.9.0.3', 'c'], 4 => [RO_IP, '/opt/fog/snapins']];
    foreach ($nodes as $group => $node) {
        $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($group, 'g$group')");
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
            . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES ('
            . "'n$group', $group, '/', '/images', " . $pdo->quote($node[1]) . ", '1', "
            . $pdo->quote($node[0]) . ", 'u', 'p')"
        );
    }
}

/**
 * Add a snapin and its group rows.
 *
 * @param \PDO   $pdo    the connection
 * @param int    $id     the snapin id
 * @param string $file   the file name
 * @param string $hash   the hash
 * @param array  $groups group id => 1 when primary, 0 when not
 *
 * @return void
 */
function roSnapin(\PDO $pdo, $id, $file, $hash, array $groups)
{
    $pdo->exec(
        'INSERT INTO `snapins` (`sID`, `sName`, `sDesc`, `sFilePath`, `sArgs`, `sReboot`, `sRunWith`,'
        . ' `sRunWithArgs`, `snapinProtect`, `sEnabled`, `sReplicate`, `sShutdown`, `sHideLog`,'
        . ' `sTimeout`, `sPackType`, `sHash`, `sSize`, `sReturnCodes`, `sRerunLimit`,'
        . " `sBeforeSoftware`, `sOS`) VALUES ($id, 'snap$id', '', " . $pdo->quote($file)
        . ", '', '0', '/bin/bash', '', 0, 1, 1, 0, 0, 30, 0, " . $pdo->quote($hash)
        . ", 1, '0=success', 3, 0, 'windows')"
    );
    foreach ($groups as $group => $primary) {
        $pdo->exec(
            'INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`)'
            . " VALUES ($id, $group, $primary)"
        );
    }
}

/**
 * The id of the other snapin replicaOwner() names, or 0 for none.
 *
 * @param string $hash     S's hash
 * @param int    $src      the source group
 * @param bool   $group    true for a group pass
 * @param int    $tgroup   the target group
 * @param string $file     the file
 *
 * @return int
 */
function roOwner($hash, $src, $group, $tgroup = 2, $file = 'f.exe')
{
    $r = \FOG\Items\Snapin::replicaOwner($file, 1, $hash, $src, $group, $tgroup, RO_IP, RO_PATH);
    return null === $r ? 0 : $r['id'];
}

// S is snapin 1: primary P (group 1), also on T (group 2).
// (a) the issue's case.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [2 => 1]);
$r = \FOG\Items\Snapin::replicaOwner('f.exe', 1, 'h1', 1, true, 2, RO_IP, RO_PATH);
$t->check('(a) S primary P in {P,T}, S\' primary T, other hash: S\' with its name', ['id' => 2, 'name' => 'snap2'] === $r);

// (b) S' primary P: it takes f from the source.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [1 => 1, 2 => 0]);
$t->check('(b) S\' primary P: none', 0 === roOwner('h1', 1, true));

// (c) the hash exemption.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'same', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'same', [2 => 1]);
$t->check('(c) equal non-empty hashes: none', 0 === roOwner('same', 1, true));
$pdo->exec("UPDATE `snapins` SET `sHash` = '' WHERE `sID` = 2");
$t->check('(c) S\' hash empty: S\'', 2 === roOwner('same', 1, true));
$pdo->exec("UPDATE `snapins` SET `sHash` = 'other' WHERE `sID` = 2");
$t->check('(c) other hash: S\'', 2 === roOwner('same', 1, true));
$t->check('(c) S hash empty and S\' hash set: S\'', 2 === roOwner('', 1, true));

// (d) S' only on H, whose node has T's address and path.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [4 => 1]);
$t->check('(d) S\' only on an aliasing group: S\'', 2 === roOwner('h1', 1, true));

// (e) S' with no group row: it is on the lowest group.
roSeed($pdo);
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 1');
roSnapin($pdo, 1, 'f.exe', 'h1', [3 => 1, 4 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', []);
$t->check('(e) S\' with no group row, lowest group T: S\'', 2 === roOwner('h1', 3, true));
// With the lowest group 1 (the source), the same S' takes f from the source.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', []);
$t->check('(e) S\' with no group row, lowest group the source: not on T, none', 0 === roOwner('h1', 1, true));

// (f) another file name, and S itself.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'g.exe', 'h2', [2 => 1]);
$t->check('(f) another file name: none', 0 === roOwner('h1', 1, true));
$t->check('(f) S itself is no owner: none', 0 === roOwner('h1', 1, true, 2, 'f.exe'));

// (g) a third source: S' primary Q (3) and also on T.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [3 => 1, 2 => 0]);
$t->check('(g) S\' primary Q and also on T: S\'', 2 === roOwner('h1', 1, true));

// (h) the node pass: target node in the source group.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1]);
roSnapin($pdo, 2, 'f.exe', 'h2', [1 => 0, 3 => 1]);
$t->check('(h) node pass, S\' on the source group: none', 0 === roOwner('h1', 1, false, 1));
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1]);
roSnapin($pdo, 2, 'f.exe', 'h2', [4 => 1]);
$t->check('(h) node pass, S\' only on an aliasing group: S\'', 2 === roOwner('h1', 1, false, 1));
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1]);
roSnapin($pdo, 2, 'f.exe', 'h2', [2 => 1]);
$t->check('(h) node pass, S\' on the target group, not on the source: S\'', 2 === roOwner('h1', 1, false, 2));
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1]);
roSnapin($pdo, 2, 'f.exe', 'h2', []);
$t->check('(h) node pass, S\' with no group row, lowest group the source: none', 0 === roOwner('h1', 1, false, 1));

// (i) no sgaPrimary row: the lowest associated group is the primary.
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [1 => 0, 2 => 0]);
$t->check('(i) S\' with no primary row, lowest group the source: none', 0 === roOwner('h1', 1, true));
roSeed($pdo);
roSnapin($pdo, 1, 'f.exe', 'h1', [1 => 1, 2 => 0]);
roSnapin($pdo, 2, 'f.exe', 'h2', [2 => 0, 3 => 0]);
$t->check('(i) S\' with no primary row, lowest group T: S\'', 2 === roOwner('h1', 1, true));

// (j) a failed read throws.
$pdo->exec('DROP TABLE `snapinGroupAssoc`');
$threw = false;
try {
    roOwner('h1', 1, true);
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('(j) the association table is gone: throws', $threw);

$t->finish();
