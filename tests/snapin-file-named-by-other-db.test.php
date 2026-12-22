<?php
/**
 * Snapin::fileNamedByOtherAt() finds another snapin that names a file (#2949).
 *
 * FOGFileDeleter asks it before it deletes a snapin file on a node. The
 * cases:
 *
 *  - another snapin names the file on the node's group: it (lowest id);
 *  - another snapin on a group with a node at the same address and path: it;
 *  - another snapin with no group row, lowest group the node's: it;
 *  - the same contents (hash) are no exemption: it;
 *  - a disabled snapin counts;
 *  - a path that differs only in slashes: it;
 *  - another file name, another letter case, another group without an alias,
 *    and the excepted snapin itself: none;
 *  - a failed read (the association table is gone) throws.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-file-named-by-other-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin file named by other DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('filenamedbyother');
$t = new FogChecks();

const FN_IP = '10.9.0.2';
const FN_PATH = 'opt/fog/snapins';

/**
 * Empty the tables, then add groups 1 and 2 (the node's) and 4 (an alias of
 * 2: the same address and snapin path), each with a node.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function fnSeed(\PDO $pdo)
{
    foreach (['snapins', 'snapinGroupAssoc', 'nfsGroups', 'nfsGroupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $nodes = [1 => ['10.9.0.1', 'a'], 2 => [FN_IP, '/opt/fog/snapins/'], 4 => [FN_IP, '/opt/fog/snapins']];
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
 * @param \PDO   $pdo     the connection
 * @param int    $id      the snapin id
 * @param string $file    the file name
 * @param string $hash    the hash
 * @param array  $groups  group id => 1 when primary, 0 when not
 * @param int    $enabled 1 or 0
 *
 * @return void
 */
function fnSnapin(\PDO $pdo, $id, $file, $hash, array $groups, $enabled = 1)
{
    $pdo->exec(
        'INSERT INTO `snapins` (`sID`, `sName`, `sDesc`, `sFilePath`, `sArgs`, `sReboot`, `sRunWith`,'
        . ' `sRunWithArgs`, `snapinProtect`, `sEnabled`, `sReplicate`, `sShutdown`, `sHideLog`,'
        . ' `sTimeout`, `sPackType`, `sHash`, `sSize`, `sReturnCodes`, `sRerunLimit`,'
        . " `sBeforeSoftware`, `sOS`) VALUES ($id, 'snap$id', '', " . $pdo->quote($file)
        . ", '', '0', '/bin/bash', '', 0, $enabled, 1, 0, 0, 30, 0, " . $pdo->quote($hash)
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
 * The id fileNamedByOtherAt() names, or 0 for none.
 *
 * @param int    $group  the node's group
 * @param int    $except the snapin id that does not count
 * @param string $file   the file
 *
 * @return int
 */
function fnOwner($group = 2, $except = 0, $file = 'f.exe')
{
    $r = \FOG\Items\Snapin::fileNamedByOtherAt($file, $except, $group, FN_IP, FN_PATH);
    return null === $r ? 0 : $r['id'];
}

// (a) another snapin on the node's group: it, with its name; the lowest id wins.
fnSeed($pdo);
fnSnapin($pdo, 5, 'f.exe', 'h', [2 => 1]);
fnSnapin($pdo, 3, 'f.exe', 'h', [2 => 1]);
$r = \FOG\Items\Snapin::fileNamedByOtherAt('f.exe', 0, 2, FN_IP, FN_PATH);
$t->check('(a) another snapin on the node group: the lowest id, with its name', ['id' => 3, 'name' => 'snap3'] === $r);

// (b) another snapin only on a group that aliases the node.
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'h', [4 => 1]);
$t->check('(b) only on an aliasing group: it', 2 === fnOwner());

// (c) no group row: it is on the lowest group.
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'h', []);
$t->check('(c) no group row, lowest group 1, node group 2: none', 0 === fnOwner(2));
$t->check('(c) no group row, node group 1 is the lowest: it', 2 === fnOwner(1));

// (d) the same hash is no exemption.
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'same', [2 => 1]);
$t->check('(d) same hash on the node group: it', 2 === fnOwner());

// (e) a disabled snapin counts.
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'h', [2 => 1], 0);
$t->check('(e) disabled snapin: it', 2 === fnOwner());

// (f) the non-matches.
fnSeed($pdo);
fnSnapin($pdo, 2, 'g.exe', 'h', [2 => 1]);
$t->check('(f) another file name: none', 0 === fnOwner());
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'h', [1 => 1]);
$t->check('(f) another group with no alias: none', 0 === fnOwner());
fnSeed($pdo);
fnSnapin($pdo, 2, 'f.exe', 'h', [2 => 1]);
$t->check('(f) the excepted snapin itself: none', 0 === fnOwner(2, 2));
$t->check('(f) no exception: it', 2 === fnOwner(2, 0));

// (f) letter case makes another file; slashes do not.
fnSeed($pdo);
fnSnapin($pdo, 2, 'F.exe', 'h', [2 => 1]);
$t->check('(f) another letter case: none', 0 === fnOwner());
fnSnapin($pdo, 3, 'f.exe', 'h', [2 => 1]);
$t->check('(f) the exact one behind it: it', 3 === fnOwner());
fnSeed($pdo);
fnSnapin($pdo, 2, '/sub//f.exe', 'h', [2 => 1]);
$t->check('(f) only the slashes differ: it', 2 === fnOwner(2, 0, 'sub/f.exe') && 2 === fnOwner(2, 0, 'sub//f.exe/'));

// (g) a failed read throws.
$pdo->exec('DROP TABLE `snapinGroupAssoc`');
$threw = false;
try {
    fnOwner();
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('(g) the association table is gone: throws', $threw);

$t->finish();
