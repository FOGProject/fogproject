<?php
/**
 * No master of a storage group with two enabled masters records a manifest
 * (#4582).
 *
 * THE RISK. A capture lands on one master, and the other one still has the old
 * files. When the other one records the manifest first, its old copy reads
 * Verified and the capture reads Failed. Then the capture is never sent, also
 * after an administrator keeps the right master.
 *
 * This runs the real ImageVerify::_verifyImage() and DeployPolicy on real
 * files and a real database:
 *  - with two masters neither records a manifest, and the row says why;
 *  - a manifest that is there stays, and is still compared;
 *  - when one master is left, it records the manifest, in both directions;
 *  - the refusal of the policy Require Verified names the cause, only then.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: php tests/image-verify-two-masters-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Service\ImageVerify;
use FOG\Util\DeployPolicy;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image verify two masters: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('verify-masters');
$t = new FogChecks();
$pdo->exec("SET SESSION sql_mode = ''");
foreach (['IMAGEVERIFYREADLIMIT' => '0', 'IMAGEVERIFYREPAIR' => '0', 'IMAGEVERIFYMAXJOBS' => '0', 'IMAGEVERIFYDEPLOYPOLICY' => 'require'] as $key => $value) {
    $pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('$key', '$value')");
}
$root = (string)tempnam(sys_get_temp_dir(), 'fogverify');
unlink($root);
register_shutdown_function(static function () use ($root) {
    exec('rm -rf ' . escapeshellarg($root));
});
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (71, 'shared')");
// Node 71 has the old files, node 72 the capture.
foreach ([71 => 'old', 72 => 'the new capture'] as $node => $text) {
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`)'
        . " VALUES ($node, 'node$node', 71, '1', '1', '$root/$node', '$root/$node')"
    );
    mkdir("$root/$node/img", 0777, true);
    file_put_contents("$root/$node/img/d1.img", $text);
    // hashFor() does not hash a file younger than a minute.
    touch("$root/$node/img/d1.img", time() - 3600);
}
$pdo->exec("REPLACE INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'type')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageGeneration`, `imageTypeID`, `imageOSID`) VALUES (71, 'img', 'img', 2, 1, 9)");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (71, 71, 1)');

mkdir($root . '/log');
ImageVerify::$log = $root . '/log/iv.log';
$service = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
$verify = new \ReflectionMethod(ImageVerify::class, '_verifyImage');
$verify->setAccessible(true);
$masters = static function (array $ids) use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = IF(`ngmID` IN (" . implode(',', $ids) . "), '1', '0') WHERE `ngmGroupID` = 71");
};
// One pass on each node, in this order: node => [state, message].
$pass = static function (array $order) use ($pdo, $service, $verify, $root) {
    $out = [];
    foreach ($order as $node) {
        $row = $pdo->query("SELECT `ngmIsMasterNode` FROM `nfsGroupMembers` WHERE `ngmID` = $node")->fetchColumn();
        ob_start();
        @unlink(ImageVerify::$log);
        $verify->invoke($service, (object)[
            'id' => $node, 'name' => "node$node", 'ftppath' => "$root/$node",
            'isMaster' => (int)$row, 'storagegroupID' => 71
        ], 71);
        $log = ob_get_clean() . @file_get_contents(ImageVerify::$log);
        $out[$node] = $pdo->query("SELECT `ivState`, `ivMessage` FROM `imageVerifications` WHERE `ivImageID` = 71 AND `ivNodeID` = $node")->fetch(\PDO::FETCH_NUM) ?: ['', $log];
    }
    return $out;
};
$manifest = static function () use ($pdo) {
    return $pdo->query('SELECT `imfSha256` FROM `imageManifestFiles` WHERE `imfImageID` = 71 AND `imfGeneration` = 2')->fetchAll(\PDO::FETCH_COLUMN);
};
$clear = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `imageManifestFiles`');
    $pdo->exec('DELETE FROM `imageVerifications`');
};
$refusal = static function ($node) {
    try {
        DeployPolicy::assertNodeVerified(new Image(71), new StorageNode($node));
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return '';
};
$why = 'the storage group has more than one master node';

$got = $pass([71, 72]);
$t->check('two masters: no manifest is recorded', [] === $manifest());
$t->check(
    'two masters: both rows say why: ' . json_encode($got),
    'notverified' === $got[71][0] && 'notverified' === $got[72][0]
        && false !== strpos($got[71][1], $why) && false !== strpos($got[72][1], $why)
);
foreach ([$refusal(72), DeployPolicy::noVerifiedCopyMessage(71, 'shared')] as $text) {
    $t->check("two masters: the refusal of the policy names the cause: $text", false !== strpos($text, '(policy Require Verified). FOG') && false !== strpos($text, $why));
}

// One master is left. The other node checks first, which is the worse order.
foreach ([72 => 71, 71 => 72] as $kept => $normal) {
    $clear();
    $masters([71, 72]);
    $pass([71, 72]);
    $masters([$kept]);
    $got = $pass([$normal, $kept, $normal]);
    $t->check(
        "node $kept stays the master: it records the manifest and is Verified, and the other one Failed: " . json_encode($got),
        'verified' === $got[$kept][0] && 'failed' === $got[$normal][0]
            && [hash_file('sha256', "$root/$kept/img/d1.img")] === $manifest()
    );
}
$text = $refusal(72);
$t->check("one master: the refusal is as before: $text", '' !== $text && false === strpos($text, $why));

// The manifest is there from before: it stays, and is compared.
$before = $manifest();
$masters([71, 72]);
$got = $pass([72, 71]);
$t->check(
    'two masters and a manifest from before: it stays, and the copies are compared: ' . json_encode($got),
    $before === $manifest() && 'verified' === $got[71][0] && 'failed' === $got[72][0]
);
$text = $refusal(72);
$t->check("two masters and a manifest: the refusal does not name them: $text", '' !== $text && false === strpos($text, $why));

// No master at all: nothing is recorded, and the copies are still compared.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0'");
$got = $pass([72, 71]);
$t->check('no master: the copies are compared: ' . json_encode($got), 'verified' === $got[71][0] && 'failed' === $got[72][0]);
$text = $refusal(72);
$t->check("no master: the refusal is as before: $text", '' !== $text && false === strpos($text, $why));

$t->finish();
