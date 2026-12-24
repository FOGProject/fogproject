<?php
/**
 * FileDeleter::deleteOnNode() for the folder of a live image (#3643).
 *
 * The queue never deletes the folder of an image that still exists. A job for
 * a live image names that image in $exceptImageID, so it does not count as a
 * user of its own folder. The risk is data loss: every other user must still
 * keep the folder, and a check that cannot be made must keep it too.
 *
 * Image 5 owns the folder img5 in every check. Only the SSH layer is stubbed.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/filedeleter-except-image-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP filedeleter except image DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Service\FileDeleter;

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('filedeleter-except');
$t = new FogChecks();

/**
 * The SSH stub: a node with the folders in $tree, by path. A folder with null
 * cannot be listed. A path in $refuse cannot be deleted.
 */
class FdeSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    public $tree = [];
    public $refuse = [];
    public $deleted = [];
    /** @var int the connects, so a check can prove there was none */
    public $connects = 0;
    /** @var bool false to refuse the connection */
    public $up = true;
    public function connect($a = '', $port = 22)
    {
        $this->connects++;
        return $this->up;
    }
    public function sftp_lstat($path)
    {
        return array_key_exists($path, $this->tree) ? ['mode' => 0040775] : false;
    }
    public function isGone($path)
    {
        return !array_key_exists($path, $this->tree);
    }
    public function listDir($path)
    {
        return $this->tree[$path] ?? null;
    }
    public function delete($path)
    {
        if (in_array($path, $this->refuse, true)) {
            return false;
        }
        $this->deleted[] = $path;
        return true;
    }
    public function disconnect()
    {
        return true;
    }
}

$log = tempnam(sys_get_temp_dir(), 'fdelog');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
$ssh = new FdeSsh();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
FogTestHarness::setStatic('FOGService', 'log', $log);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
    . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES '
    . "(1, 'n1', 1, '/', '/images', '/opt/fog/snapins', '1', '10.9.0.1', 'u', 'p')"
);
$node = (object)[
    'id' => 1, 'name' => 'n1', 'ip' => '10.9.0.1', 'user' => 'u', 'pass' => 'p',
    'ftppath' => '/images', 'snapinpath' => '/opt/fog/snapins', 'sshport' => 22
];

/**
 * Seed the images, id => path. All are in group 1. Recently Deleted is empty.
 *
 * @param array $images id => path
 *
 * @return void
 */
$seed = static function (array $images) use ($pdo, $ssh) {
    foreach (['images', 'imageGroupAssoc', 'deletedObjects', 'fileHashes'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ($images as $id => $path) {
        $pdo->prepare('INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (?, ?, ?)')
            ->execute([$id, "image$id", $path]);
        $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
    }
    $pdo->exec(
        'INSERT INTO `fileHashes` (`fhNodeID`,`fhPath`,`fhPathHash`,`fhSize`,`fhMtime`,`fhCtime`,`fhSha256`,`fhHashedAt`)'
        . " VALUES (1, '/images/img5/d1p1.img', '" . hash('sha256', '/images/img5/d1p1.img') . "', 1, 1, 1, 'x', '2000-01-01 00:00:00')"
    );
    $ssh->tree = ['/images' => ['img5'], '/images/img5' => []];
    $ssh->refuse = $ssh->deleted = [];
    $ssh->connects = 0;
    $ssh->up = true;
};
$run = static function ($path = 'img5', $except = 5, $type = 'Image') use ($node, $log) {
    file_put_contents($log, '');
    $binNeeds = [];
    $out = FileDeleter::deleteOnNode($type, $path, 1, $node, $binNeeds, $except);
    $out['log'] = (string)file_get_contents($log);
    return $out;
};
$hashes = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `fileHashes`')->fetchColumn();
};
$check = static function ($label, array $out, $result, array $deleted, $says = '') use ($t, $ssh) {
    $t->check(
        $label . ' (' . json_encode([$out, $ssh->deleted]) . ')',
        $result === $out['result'] && $deleted === $ssh->deleted
            && false !== strpos($out['text'], $says) && false !== strpos($out['log'], $out['text'])
    );
};
/** Puts an image in Recently Deleted, with its path and its group. */
$bin = static function ($id, $path) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`)'
        . " VALUES (1, 'image', ?, 'binned', '2000-01-01 00:00:00', ?)"
    )->execute([
        $id,
        json_encode([
            'root' => ['row' => ['imagePath' => $path]],
            'tables' => ['imageGroupAssoc' => [['igaStorageGroupID' => 1]]]
        ])
    ]);
};

// The image alone uses the folder.
$seed([5 => 'img5']);
$check('no ID: the image itself keeps its folder', $run('img5', 0), FileDeleter::USED, [], 'image image5 (id 5) still uses it');
$t->check('no ID: the hash rows stay', 1 === $hashes());
$check('its own ID, no other user: deleted', $run(), FileDeleter::DELETED, ['/images/img5']);
$t->check('its own ID: the hash rows go', 0 === $hashes());
$seed([5 => 'img5']);
$check('the ID of another image: the folder stays', $run('img5', 6), FileDeleter::USED, [], 'image image5 (id 5)');

// A second image on the folder, before and behind the one that is left out.
foreach ([9 => 'the lower', 3 => 'the higher'] as $other => $which) {
    $seed([5 => 'img5', $other => '/IMG5/']);
    $check("two images, the one left out has $which ID: used", $run(), FileDeleter::USED, [], "image image$other (id $other) still uses it");
}
$seed([5 => 'img5', 9 => 'img5/inner']);
$check('another image in a subfolder: used', $run(), FileDeleter::USED, [], 'image image9 (id 9)');
$seed([5 => 'img5', 9 => 'img50']);
$check('another image with a longer name is no user', $run(), FileDeleter::DELETED, ['/images/img5']);

// A kept copy in the folder.
foreach ([9 => FileDeleter::USED, 5 => FileDeleter::DELETED] as $of => $result) {
    $seed([5 => 'img5', 9 => 'elsewhere']);
    $copy = "old.movetmp.img$of.gen2";
    $ssh->tree = [
        '/images' => ['img5', 'img5.movetmp.img5.gen1'], '/images/img5' => ['sub'], '/images/img5/sub' => [$copy],
        "/images/img5/sub/$copy" => []
    ];
    $out = $run();
    if (9 === $of) {
        $check('a kept copy of another image in it: used, and its own copies stay', $out, $result, [], 'is a kept copy of image image9 (id 9)');
    } else {
        $check('only a kept copy of its own in it: deleted', $out, $result, ['/images/img5', '/images/img5.movetmp.img5.gen1']);
    }
}
$ssh->deleted = [];
$ssh->tree['/images/img5/sub'] = null;
$check('a folder in it cannot be read: failed, nothing deleted', $run(), FileDeleter::FAILED, [], 'cannot be read');

// The kept copies beside the folder.
$beside = ['img5', 'img5.movetmp', 'img5.movetmp.img5.gen1', 'img5.movetmp.img9.gen1'];
$seed([5 => 'img5', 9 => 'elsewhere']);
$ssh->tree['/images'] = $beside;
$check(
    'the copies beside it: its own go, the one of another image stays',
    $run(),
    FileDeleter::DELETED,
    ['/images/img5', '/images/img5.movetmp', '/images/img5.movetmp.img5.gen1']
);
$seed([5 => 'img5', 9 => 'img5.movetmp.img5.gen1']);
$ssh->tree['/images'] = $beside;
$out = $run();
$t->check(
    'a folder that another image has as its own path stays, whatever its name says (' . json_encode($ssh->deleted) . ')',
    ['/images/img5', '/images/img5.movetmp'] === $ssh->deleted
);
$seed([5 => 'img5']);
$ssh->tree = ['/images' => ['img5.movetmp.img5.gen1']];
$check('the folder is gone already: its own copies still go', $run(), FileDeleter::GONE, ['/images/img5.movetmp.img5.gen1']);
$ssh->tree = ['/images' => ['img5'], '/images/img5' => []];
$ssh->deleted = [];
$ssh->tree['/images'] = $beside;
$ssh->refuse = ['/images/img5'];
$check('the delete is refused: failed, and its own copies stay', $run(), FileDeleter::FAILED, []);
$ssh->refuse = ['/images/img5.movetmp.img5.gen1'];
$out = $run();
$t->check(
    'a copy that stays is no success (' . json_encode($out) . ')',
    FileDeleter::FAILED === $out['result'] && $out['retry'] && false !== strpos($out['text'], 'img5.movetmp.img5.gen1')
);

// Recently Deleted.
foreach (['img5', 'img5/inner'] as $path) {
    $seed([5 => 'img5']);
    $bin(9, $path);
    $check("Recently Deleted needs $path: used", $run(), FileDeleter::USED, [], '(id 9) in Recently Deleted still needs it');
}
$seed([5 => 'img5']);
$bin(9, 'elsewhere');
$ssh->tree['/images'] = $beside;
$out = $run();
$t->check(
    'a copy beside it of an image in Recently Deleted stays, and it is no success (' . json_encode([$out, $ssh->deleted]) . ')',
    FileDeleter::USED === $out['result'] && $out['retry'] && !in_array('/images/img5.movetmp.img9.gen1', $ssh->deleted, true)
);

// A path that could be the image store itself, or leave it. Each is refused
// before the node is asked for anything.
foreach (['', ' ', '/', '/images/img5', '\\img5', '.', '..', './img5', 'img5/.', 'img5/..', '../img5', 'a/../img5', 'a\\..\\img5'] as $path) {
    $seed([5 => 'img5']);
    $out = $run($path);
    $check('refused: ' . json_encode($path), $out, FileDeleter::FAILED, [], 'unsafe');
    $t->check('no connection for ' . json_encode($path), 0 === $ssh->connects);
}

// The node cannot be reached.
$seed([5 => 'img5']);
$ssh->up = false;
$check('no connection: failed', $run(), FileDeleter::FAILED, [], 'Failed to SSH');

// A snapin file: the ID of an image says nothing about it.
$seed([5 => 'img5']);
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (5, 'snap', 'f.exe')");
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (5, 1, 1)');
$ssh->tree['/opt/fog/snapins/f.exe'] = [];
$check('a snapin with that ID still keeps its file', $run('f.exe', 5, 'Snapin'), FileDeleter::USED, [], 'snapin snap (id 5)');

// A database read that fails: the live images, then Recently Deleted.
foreach (['deletedObjects', 'imageGroupAssoc'] as $table) {
    $seed([5 => 'img5']);
    $pdo->exec("RENAME TABLE `$table` TO `gone_$table`");
    $check("$table cannot be read: failed, nothing deleted", $run(), FileDeleter::FAILED, [], 'could not check whether another image uses it');
    $pdo->exec("RENAME TABLE `gone_$table` TO `$table`");
}
$seed([5 => 'img5']);
$bin(9, 'img5');
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{}'");
$check('an entry of Recently Deleted cannot be read: failed, nothing deleted', $run(), FileDeleter::FAILED, [], 'cannot be read');

$t->finish();
