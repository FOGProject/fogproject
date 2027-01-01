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
require_once __DIR__ . '/lib/bin-read-hook.php';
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
    public function failureText(string $text): string
    {
        return $text;
    }
    public function sftp_stat($path)
    {
        // The .mntcheck of the image folder is there (#3682).
        return ['mode' => 0100775];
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
    /** @var array each path that a delete was tried on in this run */
    public $tried = [];
    /** @var string a path whose delete throws */
    public $breaks = '';
    public function delete($path)
    {
        $this->tried[] = $path;
        if ($path === $this->breaks) {
            throw new \Exception('session lost');
        }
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
    . "(1, 'n1', 1, '/images', '/images', '/opt/fog/snapins', '1', '10.9.0.1', 'u', 'p')"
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
$run = static function ($path = 'img5', $except = 5, $type = 'Image') use ($node, $log, $ssh) {
    file_put_contents($log, '');
    $ssh->tried = [];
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
            && ('' === $says || false !== strpos($out['text'], $says)) && false !== strpos($out['log'], $out['text'])
            // On every answer: true when a delete was tried, whatever came of it.
            && ([] !== $ssh->tried) === ($out['touched'] ?? null)
    );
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

// A kept copy in the folder while image 9 is in Recently Deleted (#3735).
$holding = static function (...$copies) use ($seed, $pdo, $ssh) {
    $seed([5 => 'img5']);
    binImage($pdo, 9, 'binned', 'elsewhere');
    foreach ($copies as $copy) {
        $at = '/images/img5';
        foreach (explode('/', $copy) as $name) {
            $ssh->tree[$at][] = $name;
            $at .= '/' . $name;
            $ssh->tree += [$at => []];
        }
    }
};
foreach (['old.movetmp.img9.gen2', 'sub/old.movetmp.img9.gen2', 'sub/Old.MOVETMP.img9.gen2.3'] as $copy) {
    $holding($copy);
    $out = $run();
    $check(
        "$copy of an image in Recently Deleted: used",
        $out,
        FileDeleter::USED,
        [],
        "Not deleting image folder img5 on n1: /images/img5/$copy in it is a kept copy of image binned (id 9), which is in Recently Deleted."
    );
    $t->check("$copy of an image in Recently Deleted: tried again", $out['retry']);
}
foreach (
    [
        'old.movetmp' => 'with no ID', 'old.movetmp.img9.gen2.drop' => 'whose delete began', 'old.movetmp.img8.gen2' => 'of an image that is gone'
    ] as $copy => $which
) {
    $holding($copy);
    $check("a copy $which does not count", $run(), FileDeleter::DELETED, ['/images/img5']);
}
$holding('old.movetmp.img5.gen2');
binImage($pdo, 5, 'itself', 'elsewhere');
$check('its own copy does not count, whatever is in Recently Deleted', $run(), FileDeleter::DELETED, ['/images/img5']);
// A live owner decides, wherever its copy is: the row is done, as before.
foreach ([['a.movetmp.img9.gen1', 'b.movetmp.img7.gen1'], ['b.movetmp.img7.gen1', 'a.movetmp.img9.gen1']] as $copies) {
    $holding(...$copies);
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (7, 'live', 'elsewhere')");
    $out = $run();
    $check('a copy of each: the live image is named', $out, FileDeleter::USED, [], 'b.movetmp.img7.gen1 in it is a kept copy of image live (id 7).');
    $t->check('a copy of each: not tried again', !$out['retry']);
}
// Between two reads of the check of the copy. The first read is the one of
// the folder itself.
foreach (
    [
        'a restore' => ["INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (9, 'restored', 'elsewhere')", FileDeleter::USED, 'image restored (id 9).'],
        'a failure' => ['RENAME TABLE `deletedObjects` TO `gone_deletedObjects`', FileDeleter::FAILED, 'could not check whether another image uses it']
    ] as $what => list($sql, $result, $says)
) {
    $holding('sub/old.movetmp.img9.gen2');
    $pdo->exec('DELETE FROM `deletedObjects`');
    BinReadStatement::arm($pdo, 1, static function () use ($pdo, $sql) {
        $pdo->exec($sql);
    });
    $out = $run();
    $ran = BinReadStatement::disarm();
    $t->check("$what came between the two reads", $ran);
    $check("$what between the two reads: the folder stays", $out, $result, [], $says);
    $t->check("$what between the two reads: retry", ('a failure' === $what) === $out['retry']);
    if ($ran && 'a failure' === $what) {
        $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
    }
}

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
// A copy beside it holds a kept copy of image 9: an old build could capture
// around one (#3735).
$nested = '/images/img5.movetmp.img5.gen1';
foreach (
    [
        // The live images, the one in Recently Deleted, the answer, what goes,
        // the retry, the log lines, and how they name the owner.
        'in Recently Deleted' => [[], 9, FileDeleter::USED, ['/images/img5'], true, 1, 'binned (id 9), which is in Recently Deleted.'],
        'live' => [[9 => 'elsewhere'], 8, FileDeleter::DELETED, ['/images/img5'], false, 1, 'image9 (id 9).'],
        'gone' => [[], 8, FileDeleter::DELETED, ['/images/img5', $nested], false, 0, '']
    ] as $which => list($live, $binned, $result, $deleted, $retry, $lines, $owner)
) {
    $seed([5 => 'img5'] + $live);
    binImage($pdo, $binned, 'binned', 'elsewhere');
    $ssh->tree = [
        '/images' => ['img5', basename($nested)], '/images/img5' => [], $nested => ['old.movetmp.img9.gen2'],
        "$nested/old.movetmp.img9.gen2" => []
    ];
    $out = $run();
    $check("a copy beside it holds one of an image that is $which", $out, $result, $deleted);
    $t->check("a copy beside it holds one of an image that is $which: the retry", $retry === $out['retry']);
    $t->check(
        "a copy beside it holds one of an image that is $which: the log lines",
        $lines === substr_count($out['log'], "$nested/old.movetmp.img9.gen2 in it is a kept copy of image $owner")
    );
}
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
    binImage($pdo, 9, 'binned', $path);
    $check("Recently Deleted needs $path: used", $run(), FileDeleter::USED, [], '(id 9) in Recently Deleted still needs it');
}
$seed([5 => 'img5']);
binImage($pdo, 9, 'binned', 'elsewhere');
$ssh->tree['/images'] = $beside;
$out = $run();
$t->check(
    'a copy beside it of an image in Recently Deleted stays, and it is no success (' . json_encode([$out, $ssh->deleted]) . ')',
    FileDeleter::USED === $out['result'] && $out['retry'] && !in_array('/images/img5.movetmp.img9.gen1', $ssh->deleted, true)
);

// The same folder through another storage node record of the machine. Record 2
// is in group 2. Its image store can be in the one of record 1, the folder can
// be in it, and it can have another name of the machine.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'g2')");
/**
 * Seed image 5 with a path, and record 2.
 *
 * @param string $path    the path of image 5, '' for no such image
 * @param string $store   the FTP path of record 2, and its root path
 * @param array  $images  the images of group 2, id => path
 * @param string $host    the address of record 2
 * @param int    $enabled 1 for an enabled record 2
 *
 * @return void
 */
$second = static function (string $path, string $store, array $images = [], string $host = '10.9.0.1', int $enabled = 1) use ($seed, $pdo, $ssh) {
    $seed(('' === $path ? [] : [5 => $path]) + $images);
    $pdo->exec('DELETE FROM `imageOnNode`');
    $pdo->exec('DELETE FROM `storageNodePaths`');
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` <> 1');
    foreach (array_keys($images) as $id) {
        $pdo->exec("UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = $id");
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
        . " `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES (2, 'n2', 2, ?, ?, ?, ?, 'u', 'p')"
    )->execute([$store, $store, (string)$enabled, $host]);
    $ssh->tree = ['/images' => ['img5', 'branch'], '/images/img5' => [], '/images/branch' => ['win'], '/images/branch/win' => []];
};
$pool = static function (int $id, int $nodeID, string $ftpPath, int $enabled = 1) use ($pdo) {
    $pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $nodeID, "/web$ftpPath", $ftpPath, $enabled]);
};
$place = static function (int $imageID, int $nodeID, int $poolID, int $moving = 0) use ($pdo) {
    $pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES ($imageID, $nodeID, $poolID, $moving)");
};
$live9 = 'image image9 (id 9) still uses it';
// Not on this disk as far as the records say. The path alone keeps it (#4176).
$path9 = 'image image9 (id 9) has the image path ';
$holds = 'it holds the image store /images/branch of the storage node n2';
$none = static function () {
};
// Record 2 has a chrooted FTP user, so only its root path names the disk.
$chroot = static function (string $disk, ?callable $more = null) use ($pdo) {
    return static function () use ($disk, $more, $pdo) {
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '$disk' WHERE `ngmID` = 2");
        null === $more || $more();
    };
};
// what => [record 2, the path, more rows, the answer, the text]
foreach ([
    'a store in the store, its image has the folder' => [['branch/win', '/images/branch', [9 => 'win']], 'branch/win', $none, FileDeleter::USED, $live9],
    'a store in the store, its image is in the folder' => [['branch/win', '/images/branch', [9 => 'WIN/x']], 'branch/win', $none, FileDeleter::USED, $live9],
    'a store in the store, its image has another folder' => [['branch/win', '/images/branch', [9 => 'wi']], 'branch/win', $none, FileDeleter::DELETED, ''],
    'the folder is a store' => [['branch', '/images/branch/', [9 => 'win']], 'branch', $none, FileDeleter::USED, $holds],
    'the folder is a store that has no image' => [['branch', '/images/branch'], 'branch', $none, FileDeleter::USED, $holds],
    'the folder is a disabled store' => [['branch', '/images/branch', [], '10.9.0.1', 0], 'branch', $none, FileDeleter::USED, $holds],
    'a store is in the folder' => [['branch', '/images/branch/x/y'], 'branch', $none, FileDeleter::USED, 'the image store /images/branch/x/y of'],
    'a store with a longer name' => [['branch', '/images/branch2', [9 => 'win']], 'branch', $none, FileDeleter::DELETED, ''],
    'a store with a shorter name' => [['branch/win', '/images/bran', [9 => 'ch/win']], 'branch/win', $none, FileDeleter::DELETED, ''],
    'the store is in the other one' => [['img5', '/', [9 => 'images/img5']], 'img5', $none, FileDeleter::USED, $live9],
    'a store in the store, on another machine' => [['branch', '/images/branch', [9 => 'win'], '10.9.0.2'], 'branch', $none, FileDeleter::DELETED, ''],
    'a record with no FTP path' => [['branch', '', [9 => 'branch']], 'branch', $none, FileDeleter::USED, $path9],
    'a pool in the store, its image has the folder' => [['branch/win', '/other', [9 => 'win']], 'branch/win', static function () use ($pool, $place) {
        $pool(1, 2, '/images/branch');
        $place(9, 2, 1);
    }, FileDeleter::USED, $live9],
    'the folder is a disabled pool of this record' => [['branch', '/other'], 'branch', static function () use ($pool) {
        $pool(1, 1, '/images/branch', 0);
    }, FileDeleter::USED, 'the image store /images/branch of the storage node n1'],
    'the image is on another pool of the record' => [['img5', '/images', [9 => 'img5'], 'other.invalid'], 'img5', static function () use ($pdo, $pool, $place) {
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.1', `ngmFTPPath` = '/' WHERE `ngmID` = 2");
        $pool(1, 2, '/images');
        $pool(2, 2, '/far');
        $place(9, 2, 2);
    }, FileDeleter::USED, $path9],
    'the image moves between two pools' => [['img5', '/', [9 => 'img5']], 'img5', static function () use ($pool, $place) {
        $pool(1, 2, '/images');
        $pool(2, 2, '/far');
        $place(9, 2, 2, 1);
    }, FileDeleter::USED, $live9],
    'an image that is on the record and not in its group' => [['img5', '/far', [9 => 'img5']], 'img5', static function () use ($pdo, $pool, $place) {
        $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (3, 'g3')");
        $pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 3 WHERE `igaImageID` = 9');
        $pool(1, 1, '/images');
        $place(9, 1, 1);
    }, FileDeleter::USED, $live9],
    'an image in Recently Deleted, in a store in the store' => [['branch/win', '/images/branch'], 'branch/win', static function () use ($pdo) {
        binImage($pdo, 9, 'binned', 'win', 2);
    }, FileDeleter::USED, 'image binned (id 9) in Recently Deleted still needs it'],
    'an image in Recently Deleted, in a pool' => [['branch/win', '/other'], 'branch/win', static function () use ($pdo, $pool) {
        $pool(1, 2, '/images/branch');
        binImage($pdo, 9, 'binned', 'win', 2);
    }, FileDeleter::USED, 'image binned (id 9) in Recently Deleted still needs it'],
    'an image whose pool is not there' => [['img5', '/images', [9 => 'img5']], 'img5', static function () use ($place) {
        $place(9, 2, 99);
    }, FileDeleter::USED, $live9],
    'an image of this record that moves' => [['img5', '/far', [9 => 'img5']], 'img5', static function () use ($pdo, $pool, $place) {
        $pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 1 WHERE `igaImageID` = 9');
        $pool(1, 1, '/images');
        $place(9, 1, 1, 1);
    }, FileDeleter::USED, $live9],
    'the same disk with a chrooted FTP user' => [['img5', '/', [9 => 'img5']], 'img5', $chroot('/images'), FileDeleter::USED, $live9],
    'the same disk with a chrooted FTP user, an image in Recently Deleted' => [
        ['img5', '/'], 'img5', $chroot('/images/', static function () use ($pdo) {
            binImage($pdo, 9, 'binned', 'img5', 2);
        }), FileDeleter::USED, 'image binned (id 9) in Recently Deleted still needs it'
    ],
    'a store in the store with a chrooted FTP user' => [
        ['branch/win', '/', [9 => 'win']], 'branch/win', $chroot('/images/branch'), FileDeleter::USED, $live9
    ],
    'the folder is a store with a chrooted FTP user' => [['branch', '/'], 'branch', $chroot('/images/branch'), FileDeleter::USED, $holds],
    'a pool on the same disk with a chrooted FTP user' => [['img5', '/far', [9 => 'img5']], 'img5', static function () use ($pdo, $pool, $place) {
        $pool(1, 2, '/');
        $pdo->exec("UPDATE `storageNodePaths` SET `snpPath` = '/images' WHERE `snpID` = 1");
        $place(9, 2, 1);
    }, FileDeleter::USED, $live9],
    'another disk with a chrooted FTP user' => [['img5', '/', [9 => 'img5']], 'img5', $chroot('/far'), FileDeleter::USED, $path9],
    'a record with no root path' => [['img5', '/', [9 => 'img5']], 'img5', $chroot(''), FileDeleter::USED, $path9],
    // Another machine, which can use the same share (#4176).
    'an image of another machine with the folder' => [['img5', '/images', [9 => '/IMG5/'], '10.9.0.2'], 'img5', $none, FileDeleter::USED, $path9],
    'an image of another machine in the folder' => [['img5', '/images', [9 => 'img5/x'], '10.9.0.2'], 'img5', $none, FileDeleter::USED, $path9],
    'an image of another machine around the folder' => [
        ['branch/win', '/images', [9 => 'branch'], '10.9.0.2'], 'branch/win', $none, FileDeleter::USED, $path9
    ],
    'an image of another machine with another folder' => [
        ['img5', '/images', [9 => 'img50'], '10.9.0.2'], 'img5', $none, FileDeleter::DELETED, ''
    ],
    'an image of another machine in Recently Deleted' => [['img5', '/images', [], '10.9.0.2'], 'img5', static function () use ($pdo) {
        binImage($pdo, 9, 'binned', 'img5', 2);
    }, FileDeleter::USED, 'image binned (id 9) in Recently Deleted has the image path img5.'],
    'the root path of one record is the FTP path of the other one' => [
        ['img5', '/far', [9 => 'img5']], 'img5', static function () use ($pdo) {
            $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/disk' WHERE `ngmID` = 1");
            $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/images' WHERE `ngmID` = 2");
        }, FileDeleter::USED, $live9
    ],
    'the FTP path of this record is a link, and the FTP user of the other one is chrooted' => [
        ['branch/win', '/branch', [9 => 'win']], 'branch/win', static function () use ($pdo) {
            $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/data/images' WHERE `ngmID` = 1");
            $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/images/branch' WHERE `ngmID` = 2");
        }, FileDeleter::USED, $live9
    ],
    // A capture may replace a folder that two images share this way (#3890).
    // The ID of an image does not make a delete one.
    'another image in a store with the same path, at another address of the machine' => [
        ['img5', '/images', [9 => 'img5'], '10.9.0.3'], 'img5', static function () use ($pdo) {
            $pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (2, '10.9.0.1', 4)");
        }, FileDeleter::USED, $live9
    ],
    'only the image itself, on two records' => [['img5', '/images'], 'img5', static function () use ($pdo) {
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (5, 2, 0)');
    }, FileDeleter::DELETED, ''],
] as $what => list($of, $path, $more, $result, $says)) {
    // The job of image 5, then a normal delete: its image row is gone.
    foreach ([5, 0] as $except) {
        $second(...array_replace($of, 0 === $except ? [''] : []));
        if (0 !== $except || 'only the image itself, on two records' !== $what) {
            $more();
        }
        $out = $run($path, $except);
        $check("$what, with the ID $except", $out, $result, FileDeleter::DELETED === $result ? ["/images/$path"] : [], $says);
        // It ends by itself, or an admin corrects the records.
        $isOpen = false !== strpos($says, 'Recently Deleted') || false !== strpos($says, 'the image store')
            || in_array($what, ['the image moves between two pools', 'an image whose pool is not there', 'an image of this record that moves'], true);
        $t->check("$what, with the ID $except: the retry", $out['retry'] === $isOpen);
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/images' WHERE `ngmID` = 1");
        $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 3');
    }
}
// One machine by address and by name. Record 2 is disabled.
$node->ip = '127.0.0.1';
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` = 1");
$second('img5', '/images', [9 => 'img5'], 'localhost', 0);
$check('a disabled record with the name of the machine, a live image', $run(), FileDeleter::USED, [], $live9);
foreach ([5 => 'img5', 0 => ''] as $except => $path) {
    $second($path, '/images', [], 'localhost', 0);
    binImage($pdo, 9, 'binned', 'img5', 2);
    $out = $run('img5', $except);
    $check(
        "a disabled record with the name of the machine, an image in Recently Deleted, with the ID $except",
        $out,
        FileDeleter::USED,
        [],
        'image binned (id 9) in Recently Deleted still needs it'
    );
    $t->check("that row is tried again, with the ID $except", $out['retry']);
}
$node->ip = '10.9.0.1';
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.1' WHERE `ngmID` = 1");
// This record has the chrooted FTP user, and record 2 has the full path.
$node->ftppath = '/';
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/' WHERE `ngmID` = 1");
$second('img5', '/images', [9 => 'img5']);
$check('this record has a chrooted FTP user', $run(), FileDeleter::USED, [], $live9);
$second('img5', '/images/img5/x');
$check('this record has a chrooted FTP user, a store is in the folder', $run(), FileDeleter::USED, [], 'the image store /images/img5/x of');
$node->ftppath = '/images';
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/images' WHERE `ngmID` = 1");
// A name that nobody can resolve hides that two records are one machine. When
// that record needs the folder, it stays (#3882). Else the name is not asked.
$second('img5', '/images', [9 => 'img5'], 'gone.invalid');
$out = $run();
$check('a record whose name does not resolve needs the folder', $out, FileDeleter::FAILED, [], 'gone.invalid (storage node n2) are one machine');
$t->check('that is tried again', $out['retry']);
$second('img5', '/images', [9 => 'other'], 'gone.invalid');
$check('a record whose name does not resolve does not need it', $run(), FileDeleter::DELETED, ['/images/img5'], '');
// A restore between the two reads.
$second('branch/win', '/images/branch');
binImage($pdo, 9, 'binned', 'win', 2);
BinReadStatement::arm($pdo, 0, static function () use ($pdo) {
    $pdo->exec('DELETE FROM `deletedObjects`');
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (9, 'image9', 'win')");
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (9, 2, 1)');
});
$out = $run('branch/win');
$t->check('the restore came between the two reads', BinReadStatement::disarm());
$check('a restore on the other record between the two reads: the folder stays', $out, FileDeleter::USED, [], $live9);
// A kept copy beside the folder that is the folder of an image there.
$second('img5', '/images/', [9 => 'img5.movetmp.img5.gen1'], '10.9.0.1');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/' WHERE `ngmID` = 2");
$pdo->exec("UPDATE `images` SET `imagePath` = 'images/img5.movetmp.img5.gen1' WHERE `imageID` = 9");
$ssh->tree['/images'] = ['img5', 'img5.movetmp', 'img5.movetmp.img5.gen1'];
$out = $run();
$t->check(
    'a kept copy that an image has as its folder through another record stays: ' . json_encode($ssh->deleted),
    ['/images/img5', '/images/img5.movetmp'] === $ssh->deleted && false !== strpos($out['log'], $live9)
);
// A copy with no ID goes by the path of the image, also there.
$second('', '/', [9 => 'images/img5']);
$ssh->tree['/images/img5.movetmp'] = [];
$check('a kept copy with no ID of an image on another record', $run('img5.movetmp', 0), FileDeleter::USED, [], $live9);
// A read that fails.
foreach (['storageNodePaths', 'imageOnNode'] as $table) {
    $second('branch/win', '/images/branch');
    $pdo->exec("RENAME TABLE `$table` TO `gone_$table`");
    $out = $run('branch/win');
    $check("$table cannot be read: failed, nothing deleted", $out, FileDeleter::FAILED, [], 'could not check whether another image uses it');
    $t->check("$table cannot be read: retry", $out['retry']);
    $pdo->exec("RENAME TABLE `gone_$table` TO `$table`");
}
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` <> 1');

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
binImage($pdo, 9, 'binned', 'img5');
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{}'");
$check('an entry of Recently Deleted cannot be read: failed, nothing deleted', $run(), FileDeleter::FAILED, [], 'cannot be read');
// The text says how to end it (#4528). A storage node reads an empty name.
$wayOut = 'The copy of %s in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.';
$check('and the text names the entry and the way out', $run(), FileDeleter::FAILED, [], sprintf($wayOut, 'binned'));
$pdo->exec("UPDATE `deletedObjects` SET `doName` = '', `doDeletedAt` = '2026-01-02 03:04:05'");
$binID = (int)$pdo->query('SELECT `doID` FROM `deletedObjects`')->fetchColumn();
$check('an entry with no name goes by its ID', $run(), FileDeleter::FAILED, [], sprintf($wayOut, "ID $binID, deleted 2026-01-02 03:04:05"));
$pdo->exec("UPDATE `deletedObjects` SET `doName` = 'binned'");
// With the place in columns the copy is not needed (#3781). A place that is
// known in part only is not known.
$pdo->exec("UPDATE `deletedObjects` SET `doFilePath` = 'img5'");
foreach (['NULL', "''", "'['", "'5'"] as $groups) {
    $pdo->exec("UPDATE `deletedObjects` SET `doFileGroups` = $groups");
    $check("a damaged entry, the groups are $groups: failed, nothing deleted", $run(), FileDeleter::FAILED, [], 'cannot be read');
}
$pdo->exec("UPDATE `deletedObjects` SET `doFileGroups` = '[1]'");
$check('a damaged entry that needs the folder: used', $run(), FileDeleter::USED, [], 'image binned (id 9) in Recently Deleted still needs it.');
$pdo->exec("UPDATE `deletedObjects` SET `doFilePath` = 'other'");
$check('a damaged entry that needs another folder: deleted', $run(), FileDeleter::DELETED, ['/images/img5']);
// A copy that does not name its path does not say that it has no files.
$seed([5 => 'img5']);
binImage($pdo, 9, 'binned', 'img5');
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{\"root\":{\"row\":{\"imageID\":9}}}'");
$check('an entry with no path in its copy: failed, nothing deleted', $run(), FileDeleter::FAILED, [], 'cannot be read');

// 'touched' when the answer is no success, and a delete was tried.
$seed([5 => 'img5']);
$ssh->breaks = '/images/img5';
$out = $run();
$check('the session is lost in the delete: failed, and files can be gone', $out, FileDeleter::FAILED, [], 'session lost');
$t->check('that answer says touched', $out['touched']);
$ssh->breaks = '/images/img5.movetmp.img5.gen1';
$ssh->tree['/images'] = ['img5', 'img5.movetmp.img5.gen1'];
$out = $run();
$check('the session is lost at a kept copy: failed, and the folder is gone', $out, FileDeleter::FAILED, ['/images/img5'], 'session lost');
$t->check('that answer says touched too', $out['touched']);
$ssh->breaks = '';

// 'touched' covers one call: the next one finds the folder gone.
$seed([5 => 'img5']);
$check('the first call deletes the folder', $run(), FileDeleter::DELETED, ['/images/img5']);
$ssh->tree = ['/images' => []];
$ssh->deleted = [];
$out = $run();
$check('the second call: gone', $out, FileDeleter::GONE, []);
$t->check('the second call is not touched', !$out['touched']);

// An unknown type has no folder on the node. Nothing asks the node.
foreach (['IMAGE', 'Snapins', ''] as $type) {
    $seed([]);
    $ssh->tree = ['/' => ['etc'], '/etc' => []];
    $out = $run('etc', 0, $type);
    $check("the type '$type' is refused", $out, FileDeleter::FAILED, [], 'unsafe');
    $t->check("the type '$type': no retry, no connection", false === $out['retry'] && 0 === $ssh->connects);
}
foreach (['Image' => 'ftppath', 'Snapin' => 'snapinpath'] as $type => $field) {
    $was = $node->$field;
    // The node is wrong, not the row: it is tried again.
    foreach (['', ' ', '/..', '/images/..', '/images/../'] as $folder) {
        $seed([]);
        $ssh->tree = ['/etc' => [], rtrim($folder, '/') . '/etc' => []];
        $node->$field = $folder;
        $out = $run('etc', 0, $type);
        if ('Snapin' === $type && '' === trim($folder)) {
            $check("a node with the snapin folder '$folder' has no snapins", $out, FileDeleter::GONE, [], 'no snapin folder');
            $t->check("Snapin, '$folder': no retry, no connection", !$out['retry'] && 0 === $ssh->connects);
            continue;
        }
        $check("$type: a node with the folder '$folder' is refused", $out, FileDeleter::FAILED, [], "etc on n1: the folder \"$folder\" of the storage node");
        $t->check("$type, '$folder': retry, no connection", $out['retry'] && 0 === $ssh->connects);
        $out = $run('.', 0, $type);
        $t->check("$type, '$folder': an unsafe path is no reason to retry", FileDeleter::FAILED === $out['result'] && !$out['retry']);
    }
    // '/' is right: a chrooted SFTP user sees the storage folder there.
    foreach (['/', '//'] as $folder) {
        $seed([]);
        $ssh->tree = ['/lab' => ['file'], '/lab/file' => []];
        $node->$field = $folder;
        $check("$type: a node with the folder '$folder' deletes", $run('lab/file', 0, $type), FileDeleter::DELETED, ['/lab/file']);
    }
    $node->$field = $was;
}

// The folders that FOG keeps for itself.
$node->ftppath = '/images';
foreach (
    ['.chunks', '.chunks/fog-x/archive', '.CHUNKS', '.CHUNKS/index', ' .chunks', '.chunks\\x', '.fog-pull', '.fog-pull/x', '.Fog-Pull'] as $path
) {
    foreach ([0, 5] as $except) {
        $seed([5 => 'img5']);
        $ssh->tree["/images/$path"] = [];
        $out = $run($path, $except);
        $check("$path is refused, with the ID $except", $out, FileDeleter::FAILED, [], 'unsafe');
        $t->check("$path, $except: no retry, no connection", false === $out['retry'] && 0 === $ssh->connects);
    }
}
foreach (['img5.movetmp', 'img5.movetmp.img5.gen1', 'lab/img5.MOVETMP.drop', 'img5.movetmp/x'] as $path) {
    $seed([5 => $path]);
    $ssh->tree["/images/$path"] = [];
    $out = $run($path);
    $check("$path is refused as the folder of a live image", $out, FileDeleter::FAILED, [], 'unsafe');
    $t->check("$path: no retry, no connection", false === $out['retry'] && 0 === $ssh->connects);
    // A user with full access can queue it, and so can the delete of an old
    // image with such a path.
    $seed([]);
    $ssh->tree["/images/$path"] = [];
    $check("$path goes for the queue", $run($path, 0), FileDeleter::DELETED, ["/images/$path"]);
}
foreach (['.chunksx', 'win/.chunks', 'img5.movetmpx'] as $path) {
    $seed([5 => $path]);
    $ssh->tree["/images/$path"] = [];
    $check("$path is no reserved path", $run($path), FileDeleter::DELETED, ["/images/$path"]);
}
$seed([]);
$ssh->tree = ['/opt/fog/snapins/.chunks' => []];
$check('a snapin file has no reserved names', $run('.chunks', 0, 'Snapin'), FileDeleter::DELETED, ['/opt/fog/snapins/.chunks']);

// The queue: a refused row is complete, and a row of a kept copy is done.
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FILEDELETEQUEUEGLOBALENABLED', '1')");
FogTestHarness::setStatic('FOGService', 'zzz', 0);
$seed([]);
$ssh->tree = ['/' => ['etc'], '/etc' => []];
$rows = ['etc' => 'IMAGE', '.chunks/fog-x' => 'Image', 'img5.movetmp.img5.gen1' => 'Image', 'after' => 'Image'];
foreach ($rows as $path => $type) {
    $ssh->tree["/images/$path"] = [];
    $pdo->prepare(
        'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`, `fdqCreateBy`, `fdqState`, `fdqPathType`)'
        . " VALUES (?, 1, '2000-01-01 00:00:00', 'tester', 1, ?)"
    )->execute([$path, $type]);
}
file_put_contents($log, '');
$pass = new \ReflectionMethod(FileDeleter::class, '_commonOutput');
if (PHP_VERSION_ID < 80100) {
    $pass->setAccessible(true);
}
$pass->invoke((new \ReflectionClass(FileDeleter::class))->newInstanceWithoutConstructor());
$t->check(
    'the queue deletes the kept copy and the next row, and nothing else (' . json_encode($ssh->deleted) . ')',
    ['/images/img5.movetmp.img5.gen1', '/images/after'] === $ssh->deleted
);
$t->check(
    'every row is complete, and the log names two as unsafe',
    count($rows) === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqState` = 4')->fetchColumn()
        && 2 === substr_count((string)file_get_contents($log), 'Skipping unsafe queued delete path')
);
// A wrong folder of the node: the rows stay in the queue, and go when it is right.
$queued = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqState` = 1')->fetchColumn();
};
$service = (new \ReflectionClass(FileDeleter::class))->newInstanceWithoutConstructor();
foreach (['', '/..', '/images/..'] as $folder) {
    $pdo->exec('DELETE FROM `fileDeleteQueue`');
    $seed([]);
    $ssh->tree = ['/images' => ['f'], '/images/f' => [], '/snap' => ['f'], '/snap/f' => []];
    foreach (['Image', 'Snapin'] as $type) {
        $pdo->exec(
            'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`, `fdqCreateBy`, `fdqState`, `fdqPathType`)'
            . " VALUES ('f', 1, '2000-01-01 00:00:00', 'tester', 1, '$type')"
        );
    }
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmFTPPath` = ?, `ngmSnapinPath` = ?')->execute([$folder, $folder]);
    $pass->invoke($service);
    // With no snapin folder the snapin row is done.
    $t->check(
        "the queue, the node has the folder '$folder': the rows stay",
        [] === $ssh->deleted && ('' === $folder ? 1 : 2) === $queued()
    );
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/images', `ngmSnapinPath` = '/snap'");
    $pass->invoke($service);
    $t->check(
        "the queue, '$folder' is corrected: every row is done",
        ('' === $folder ? ['/images/f'] : ['/images/f', '/snap/f']) === $ssh->deleted && 0 === $queued()
    );
}

$t->finish();
