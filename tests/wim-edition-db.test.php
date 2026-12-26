<?php
/**
 * Several images from one WIM file: the images themselves (#3571).
 *
 * THE RISK. An edition is a second way to the file of its owner. It must
 * never give the owner's folder to code that replaces, moves or deletes
 * files, and it must stop when the file is no longer the one it was chosen
 * from: the same index can then be another Windows edition.
 *
 *  1. create() makes one row, with no storage group and no second file.
 *  2. Each refusal of create() and choose(): its text, its code, and nothing
 *     changed.
 *  3. A new import, a capture or a new path on the owner makes the edition
 *     not current. A choice makes it current again, after an import only.
 *  4. The fixed fields of an edition: model, page and API. An edition is not
 *     the local image of a remote pull link.
 *  5. An edition gets no storage group row, by any writer or any reader.
 *  6. The deletes of an owner and of an edition, one by one and in one
 *     request (#3730).
 *  7. A restore from Recently Deleted.
 *  8. The lists that must not return an edition, and the Storage Report.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/**
 * Gives a request in a child process the SSH double, and the scope listener.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition DB: FOG_TEST_DSN not set\n";
    exit(0);
}
// The page ends the request for an image out of scope, so that case runs in
// a child process, on the database of its parent.
$deleteCase = (array)json_decode((string)getenv('WED_DELETE'), true);

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Audit\StorageStats;
use FOG\Items\Image;
use FOG\Items\ImageAssociation;
use FOG\Items\RecycleBin;
use FOG\Items\RemoteImage;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Router\Route;
use FOG\Util\ImageSource;
use FOG\Util\WimEdition;
use FOG\Util\WimImport;

$t = new FogChecks();
$database = $deleteCase ? (string)getenv('WED_DELETE_DB') : wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('wim-edition-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
wedRig();
$root = wedRoot();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
if (!$deleteCase) {
    wedLookups($pdo);
}

/** The real image page. Only the request around it is a stand-in. */
class WedPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** The real storage group page. */
class WedGroupPage extends \FOG\Pages\StorageGroupManagement
{
    use EfdPageStub;
}

if ($deleteCase) {
    wedDeny($deleteCase['deny']);
    wedCan('image.*');
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'deletemulti';
    $GLOBALS['filter_input_array_fixture'] = ['remitems' => $deleteCase['ids']];
    register_shutdown_function(static function () {
        echo 'WED:' . (int)http_response_code();
    });
    try {
        (new WedPage())->deletemulti();
    } catch (EfdSent $sent) {
        http_response_code((int)$sent->status);
        echo json_encode($sent->body);
    }
    exit(0);
}

$seed = static function () use ($pdo, $root) {
    wedSeed($pdo, $root);
};
$sql = static function ($statement) use ($pdo) {
    return static function () use ($pdo, $statement) {
        $pdo->exec($statement);
    };
};
$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
// Every row that a refusal must not change.
$world = static function () use ($pdo) {
    $all = [];
    foreach (['images', 'imageGroupAssoc', 'imageManifestFiles', 'imageVerifications', 'fileDeleteQueue', 'deletedObjects'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$create = static function ($name = 'New', $index = 5, $ownerID = 1) {
    return wedAsk(static function () use ($name, $index, $ownerID) {
        return WimEdition::create($ownerID, $name, $index);
    });
};
$choose = static function ($index = 5, $imageID = 2) {
    return wedAsk(static function () use ($index, $imageID) {
        return WimEdition::choose($imageID, $index);
    });
};
// [owner, index, applied bytes, generation] of an image.
$row = static function ($id) use ($pdo) {
    return array_map('intval', (array)$pdo->query(
        'SELECT `imageWimSourceID`, `imageWimIndex`, `imageWimAppliedBytes`, `imageGeneration`'
        . " FROM `images` WHERE `imageID` = $id"
    )->fetch(\PDO::FETCH_NUM));
};
$current = static function () {
    return WimImport::importedIndex(new Image(2));
};

// ------------------------------------------------------------ 1. it works

$seed();
// Not the defaults, so that a setting that is not copied shows.
$pdo->exec("UPDATE `images` SET `imageWimCompress` = 'fast', `imageWimRecovery` = 1, `imageWimFastStartupOff` = 1 WHERE `imageID` = 1");
$owner = $pdo->query('SELECT * FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_ASSOC);
$groups = $one('SELECT CONCAT_WS(\':\', `igaImageID`, `igaStorageGroupID`, `igaPrimary`) FROM `imageGroupAssoc` ORDER BY `igaID`');
$count = (int)$one('SELECT COUNT(*) FROM `images`');
$id = $create(' Win11 Education ', 5);
$t->check('create() answers the ID of the new image: ' . json_encode($id), is_int($id) && $id > 4);
$new = $pdo->query('SELECT * FROM `images` WHERE `imageID` = ' . (int)$id)->fetch(\PDO::FETCH_ASSOC);
$t->check('it makes one row, with the name', $count + 1 === (int)$one('SELECT COUNT(*) FROM `images`') && 'Win11 Education' === $new['imageName']);
$t->check('the row has the owner, the index, its size and the generation of the owner', [1, 5, 5000, 4] === $row($id));
$t->check('the path is a made-up folder: ' . $new['imagePath'], 1 === preg_match('/\Awim-edition-[0-9a-f]{16}\z/', $new['imagePath']));
$t->check(
    'it is enabled, and is not replicated or offered to another server',
    ['1', '0', '0'] === [(string)$new['imageEnabled'], (string)$new['imageReplicate'], (string)$new['imageAllowRemotePull']]
);
$copied = [
    'osID' => 'imageOSID', 'imageTypeID' => 'imageTypeID', 'imagePartitionTypeID' => 'imagePartitionTypeID',
    'archID' => 'imageArchID', 'format' => 'imageFormat', 'compress' => 'imageCompress',
    'wimCompress' => 'imageWimCompress', 'wimRecovery' => 'imageWimRecovery',
    'wimFastStartupOff' => 'imageWimFastStartupOff', 'engine' => 'imageEngine'
];
$t->check('every copied field is tested', array_keys($copied) === (new \ReflectionClassConstant(WimEdition::class, 'COPIED'))->getValue());
$t->check(
    'it has the settings of the owner',
    array_intersect_key($owner, array_flip($copied)) === array_intersect_key($new, array_flip($copied))
);
$t->check(
    'no storage group row is written',
    $groups === $one('SELECT CONCAT_WS(\':\', `igaImageID`, `igaStorageGroupID`, `igaPrimary`) FROM `imageGroupAssoc` ORDER BY `igaID`')
        && 0 === wedGroupRows($pdo)
);
$t->check('the owner does not change', $owner === $pdo->query('SELECT * FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_ASSOC));
$t->check(
    'there is no second copy of the file, and no session is open',
    ['cap', 'linux', 'win11'] === array_values(array_diff(scandir($root), ['.', '..']))
        && ['image.wim'] === array_values(array_diff(scandir("$root/win11"), ['.', '..'])) && 0 === WidSsh::$open
);
$other = $create('Win11 Two', 5);
$t->check(
    'two editions can have one index, each with a path of its own',
    is_int($other) && '2' === $one("SELECT COUNT(DISTINCT `imagePath`) FROM `images` WHERE `imageID` IN ($id, $other)")
);
$got = $choose(5);
$t->check(
    'choose() answers the keys of an import: ' . json_encode($got),
    ['index' => 5, 'name' => 'Windows 11 Education', 'appliedBytes' => 5000, 'generation' => 4] === $got && [1, 5, 5000, 4] === $row(2)
);
$t->check('choose() keeps the name and the path', 'Win11 Pro|' . WED_PATH === $one("SELECT CONCAT_WS('|', `imageName`, `imagePath`) FROM `images` WHERE `imageID` = 2"));

// ------------------------------------------------------- 2. each refusal

$file = "$root/win11/image.wim";
$noFile = '409 The image that holds the WIM file of %s has no imported file.';
$notImported = '409 image.wim is not the file that was imported and verified. Import it and wait for the verification.';
$pending = '409 FOG has not verified the imported file yet. Try again in a few minutes.';
$changed = '409 The WIM file changed while FOG read it. Try again.';
$lost = '409 The storage node node1 could not be read over SSH. Nothing was changed.';
$fail = static function ($call) {
    return static function () use ($call) {
        WidSsh::$fail = $call;
    };
};
$onRead = static function ($statement) use ($pdo) {
    return static function () use ($pdo, $statement) {
        WidSsh::$onRead = static function () use ($pdo, $statement) {
            $pdo->exec($statement);
        };
    };
};
$nothing = static function () {
};
// The state after an import, before the verification: generation 5 has no
// manifest (#3730). $change then makes it another state.
$imported = static function (?callable $change = null) {
    return static function () use ($change) {
        WimImport::import(1, 1);
        if ($change) {
            $change();
        }
        clearstatcache();
    };
};
$cases = [
    'an imported file that is not verified yet' => [$pending, $imported()],
    'an imported file, then a file of another size' => [$notImported, $imported(static function () use ($file) {
        $time = filemtime($file);
        file_put_contents($file, wimFile(wedFile()) . 'x');
        touch($file, $time);
    })],
    // The verification refuses it for good, so to wait would not help.
    'an imported file, then a file of the same size at another time' => [$notImported, $imported(static function () use ($file) {
        touch($file, time() + 60);
    })],
    'an imported file, and another index of the owner' => [$notImported, $imported($sql('UPDATE `images` SET `imageWimIndex` = 2 WHERE `imageID` = 1'))],
    'an imported file, and a manifest of another file' => [$notImported, $imported($sql(
        "INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`) VALUES (1, 5, 'other.wim', 9, 'x', NOW())"
    ))],
    'an imported file, and a verified file of another size' => [$notImported, $imported($sql(
        "INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`) VALUES (1, 5, 'image.wim', 9, 'x', NOW())"
    ))],
    'a captured file' => [$noFile, $sql('UPDATE `images` SET `imageWimAppliedBytes` = 0, `imageWimIndex` = 1 WHERE `imageID` = 1')],
    'a file of another size' => [$notImported, static function () use ($file) {
        file_put_contents($file, wimFile(array_slice(wedFile(), 0, 5)) . 'x');
    }],
    'no verified file, and no import on record' => [$notImported, $sql('DELETE FROM `imageManifestFiles`')],
    'a verified file of an older generation' => [$notImported, $sql('UPDATE `imageManifestFiles` SET `imfGeneration` = 3')],
    'another file in the manifest' => [$notImported, $sql("UPDATE `imageManifestFiles` SET `imfPath` = 'other.wim'")],
    'an index of the owner with another size' => [$notImported, $sql('UPDATE `images` SET `imageWimAppliedBytes` = 999 WHERE `imageID` = 1')],
    'an index of the owner that the file does not have' => [$notImported, $sql('UPDATE `images` SET `imageWimIndex` = 9 WHERE `imageID` = 1')],
    'an owner that is imported again in the read' => [$changed, $onRead('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1')],
    'no connection' => [$lost, $fail('connect')],
    'a session that drops at the XML data' => [$lost, $fail('read 2')],
    'a Partclone owner' => ['409 Only a WIM image can import a WIM file.', $sql("UPDATE `images` SET `imageEngine` = 'partclone' WHERE `imageID` = 1")],
];
foreach ($cases as $what => list($want, $change)) {
    foreach (['create' => 'New', 'choose' => 'Win11 Pro'] as $call => $name) {
        $seed();
        $change();
        $before = $world();
        $got = 'create' === $call ? $create() : $choose();
        // The change of a race lands in the read, before the refusal.
        if (null === WidSsh::$onRead && $changed === $want) {
            $before = $world();
            $before['images'][0]['imageGeneration'] = $world()['images'][0]['imageGeneration'];
        }
        $t->check("$call(), $what: " . json_encode($got), sprintf($want, $name) === $got);
        $t->check(
            "$call(), $what: nothing is changed, and no session is open",
            $before === $world() && 4 === count($world()['images']) && 0 === WidSsh::$open
        );
    }
}
foreach ([
    0 => '400 image.wim has no index 0.',
    6 => '400 image.wim has no index 6.',
    3 => '409 Index 3 has no Windows installation that FOG can deploy.',
    4 => '409 Index 4 is for another processor architecture than this image.',
] as $index => $want) {
    foreach (['create', 'choose'] as $call) {
        $seed();
        $before = $world();
        $got = 'create' === $call ? $create('New', $index) : $choose($index);
        $t->check("$call(), index $index: " . json_encode($got), $want === $got && $before === $world());
    }
}
foreach ([
    'an empty name' => ['', 1, '400 An image name is required'],
    'a name of spaces' => ['  ', 1, '400 An image name is required'],
    'a name that the column would cut' => [str_repeat('n', 41), 1, '400 The image name must be 1 to 40 characters.'],
    'a used name' => ['Linux', 1, '409 An image already exists with this name!'],
    'the name of an edition' => ['Win11 Pro', 1, '409 An image already exists with this name!'],
    'an edition as the owner' => ['New', 2, '409 This image uses the WIM file of another image. Create the edition from that image.'],
    'a captured WIM image as the owner' => ['New', 4, sprintf($noFile, 'New')],
    'a Partclone image as the owner' => ['New', 3, '409 Only a WIM image can import a WIM file.'],
    'an owner that is not there' => ['New', 99, '404 No such image.'],
] as $what => list($name, $ownerID, $want)) {
    $seed();
    $before = $world();
    $got = $create($name, 5, $ownerID);
    $t->check("create(), $what: " . json_encode($got), $want === $got && $before === $world() && 0 === WidSsh::$connects);
}
$t->check('a name of 40 characters is accepted', is_int($create(str_repeat('n', 40))));
// The name is taken after the check of the name.
$seed();
$onRead("UPDATE `images` SET `imageName` = 'New' WHERE `imageID` = 3")();
$got = $create('New');
$t->check('create(), a name that another request takes: ' . json_encode($got), '409 An image already exists with this name!' === $got
    && 4 === count($world()['images']));
// A database error of the save is a fault, with no detail and no row.
$general = '500 ' . \FOG\Router\Problem::genericText();
foreach (['INSERT' => $create, 'UPDATE' => $choose] as $verb => $call) {
    $seed();
    $before = $world();
    $pdo->exec("CREATE TRIGGER `wed_no_save` BEFORE $verb ON `images` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
    $got = $call();
    $pdo->exec('DROP TRIGGER `wed_no_save`');
    $t->check("a save that fails ($verb) is a 500, and nothing is changed: " . json_encode($got), $general === $got && $before === $world());
}
// The owner is deleted while the file is read.
$seed();
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
$onRead('DELETE FROM `images` WHERE `imageID` = 1')();
$got = $create();
$t->check('create(), an owner that is deleted in the read: ' . json_encode($got), $changed === $got && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
// The index was selected in an older file (#3619). A file of the same size at
// another time passes the check of the manifest, so only the fileId can tell.
$other = '409 The folder or the file changed after Read file. Click Read file again, then select the index.';
foreach ([
    'create()' => static function ($fileId) {
        return WimEdition::create(1, 'New', 5, $fileId);
    },
    'import() on the edition' => static function ($fileId) {
        return WimImport::import(2, 5, $fileId);
    },
] as $what => $call) {
    $ask = static function ($fileId) use ($call) {
        clearstatcache();
        return wedAsk(static function () use ($call, $fileId) {
            return $call($fileId);
        });
    };
    $seed();
    clearstatcache();
    $old = WimImport::read(2)['fileId'];
    touch($file, time() + 60);
    $before = $world();
    foreach (['an older file' => $old, 'no file' => ''] as $which => $fileId) {
        $got = $ask($fileId);
        $t->check("$what, the fileId of $which: " . json_encode($got), $other === $got && $before === $world() && 0 === WidSsh::$open);
    }
    clearstatcache();
    $now = WimImport::read(2)['fileId'];
    $t->check("$what, the fileId of the file now", $old !== $now && !is_string($ask($now)));
    $seed();
    $t->check("$what does not ask with no fileId", !is_string($ask(null)));
    // A file that nobody imported needs an import. A new Read file would not help.
    $seed();
    clearstatcache();
    $old = WimImport::read(2)['fileId'];
    file_put_contents($file, wimFile(wedFile()) . 'x');
    $got = $ask($old);
    $t->check("$what, a file that is not imported says so first: " . json_encode($got), $notImported === $got);
}
// The owner is out of scope: choose() is the check of the page and the APIs.
$seed();
wedDeny([1]);
wedCan('image.*');
$t->check('choose() with an owner out of scope is a missing image, before a connect: ' . json_encode($choose()), '404 No such image.' === $choose() && 0 === WidSsh::$connects);
$got = wedAsk(static function () {
    return WimImport::read(2);
});
$t->check('and so is a read', '404 No such image.' === $got && 0 === WidSsh::$connects);
$got = wedAsk(static function () {
    return WimImport::place(2);
});
$t->check('and so is the folder', '404 No such image.' === $got);

// ------------------------------------------- 3. is the edition current?

$seed();
$read = wedAsk(static function () {
    return WimImport::read(2);
});
$t->check(
    'read() of an edition is the file of the owner, with the index of the edition: ' . json_encode($read),
    is_array($read) && "$root/win11" === $read['folder'] && 2 === $read['index'] && 5 === count($read['editions'])
);
$ways = [
    'a new import' => static function () {
        WimImport::import(1, 1);
    },
    'a new path' => static function () {
        (new Image(1))->set('path', 'moved')->save();
    },
    // What the landing of a capture does (tests/wim-import-db.test.php).
    'a capture' => $sql('UPDATE `images` SET `imageGeneration` = 5, `imageWimIndex` = 1, `imageWimAppliedBytes` = 0 WHERE `imageID` = 1'),
    // The real pull is in tests/remote-pull-pass-db.test.php.
    'a remote pull of a captured image' => $sql('UPDATE `images` SET `imageGeneration` = 5, `imageWimIndex` = 1, `imageWimAppliedBytes` = 0 WHERE `imageID` = 1'),
];
foreach ($ways as $what => $change) {
    $seed();
    $t->check("$what: the edition is current before it", 2 === $current());
    $change();
    $t->check("$what: the owner has a higher generation", $row(1)[3] > 4);
    $t->check("$what: the row of the edition is not touched", [1, 2, 20000000000, 4] === $row(2));
    $t->check("$what: the edition is not current", 0 === $current());
    if ('a new import' !== $what) {
        $got = $choose();
        $t->check("$what: a choice is refused until there is a new import: " . json_encode($got), sprintf($noFile, 'Win11 Pro') === $got);
        continue;
    }
    $got = $choose();
    $t->check("$what: a choice is refused until the file is verified: " . json_encode($got), $pending === $got);
    $pdo->exec(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . ' VALUES (1, 5, \'image.wim\', ' . filesize($file) . ", 'x', NOW())"
    );
    $read = WimImport::read(2);
    $t->check("$what: read() then says index 0", 0 === $read['index']);
    $got = wedAsk(static function () {
        return WimImport::import(2, 5);
    });
    $t->check(
        "$what: import() on the edition chooses, and it is current: " . json_encode($got),
        ['index' => 5, 'name' => 'Windows 11 Education', 'appliedBytes' => 5000, 'generation' => 5] === $got
            && [1, 5, 5000, 5] === $row(2) && 5 === $current() && 5 === $row(1)[3]
    );
}

// ----------------------------------------------------- 4. the fixed fields

$fixed = '400 Image Win11 Pro uses the WIM file of another image. Only its name, description, Enabled and Protected can change.';
$changes = [
    'path' => 'other', 'osID' => 2, 'imageTypeID' => 2, 'imagePartitionTypeID' => 2, 'archID' => 2, 'format' => 0,
    'compress' => 9, 'wimCompress' => 'fast', 'wimRecovery' => 1, 'wimFastStartupOff' => 1, 'toReplicate' => 1,
    'allowRemotePull' => 1, 'archiveKeep' => 3
];
$t->check('every fixed field is tested', array_keys($changes) === (new \ReflectionClassConstant(WimEdition::class, 'FIXED'))->getValue());
foreach ($changes as $field => $value) {
    $seed();
    $before = $world();
    $got = wedAsk(static function () use ($field, $value) {
        return (new Image(2))->set($field, $value)->save() ? 'saved' : 'not saved';
    });
    $t->check("an edition refuses another $field: " . json_encode($got), $fixed === $got && $before === $world());
    $got = wedAsk(static function () use ($field) {
        $Image = new Image(2);
        return $Image->set($field, $Image->get($field))->set('description', $field)->save() ? 'saved' : 'not saved';
    });
    $t->check("an edition takes the stored $field: " . json_encode($got), 'saved' === $got && $field === $one('SELECT `imageDesc` FROM `images` WHERE `imageID` = 2'));
}
$seed();
$got = wedAsk(static function () {
    return (new Image(2))->set('engine', 'partclone')->save() ? 'saved' : 'not saved';
});
$t->check('engine keeps its own refusal: ' . json_encode($got), is_string($got) && 'saved' !== $got && $fixed !== $got);
$got = wedAsk(static function () {
    return (new Image(2))->set('name', 'Renamed')->set('description', 'd')->set('isEnabled', 0)->set('protected', 1)->save() ? 'saved' : 'not saved';
});
$t->check(
    'the four other fields can change: ' . json_encode($got),
    'saved' === $got && 'Renamed|d|0|1' === $one("SELECT CONCAT_WS('|', `imageName`, `imageDesc`, `imageEnabled`, `imageProtect`) FROM `images` WHERE `imageID` = 2")
        && [1, 2, 20000000000, 4] === $row(2)
);
// An edition has no files, so it is never the local image of a pull link.
$seed();
$pdo->exec('DELETE FROM `remoteServers`');
$pdo->exec("INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`) VALUES (1, 'src', 'https://src.example.test/fog')");
$linkTo = static function ($imageID) {
    return wedAsk(static function () use ($imageID) {
        return (new RemoteImage())->set('remoteServerID', 1)->set('remoteImageID', 40 + $imageID)
            ->set('localImageID', $imageID)->save() ? 'saved' : 'not saved';
    });
};
$toEdition = static function () {
    return wedAsk(static function () {
        return (new Image(4))->set('wimSourceID', 1)->save() ? 'saved' : 'not saved';
    });
};
$got = $linkTo(2);
$t->check(
    'an edition gets no pull link: ' . json_encode($got),
    '400 Image Win11 Pro uses the WIM file of another image, so it cannot be pulled from another FOG server.' === $got
        && '0' === $one('SELECT COUNT(*) FROM `remoteImages`')
);
$t->check('its owner can have one', 'saved' === $linkTo(1));
$t->check('another WIM image can have one', 'saved' === $linkTo(4));
$got = $toEdition();
$t->check(
    'an image with a pull link does not become an edition: ' . json_encode($got),
    '400 Image Captured is pulled from another FOG server, so it cannot use the WIM file of another image.' === $got
        && 0 === $row(4)[0]
);
$pdo->exec('DELETE FROM `remoteServers`');
$pdo->exec('DELETE FROM `remoteImages`');
$t->check('without the link, that save is not refused', 'saved' === $toEdition() && 1 === $row(4)[0]);
$http = static function ($method, $uri, $body = '', array $env = []) use ($database) {
    $env += ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, '' === $body ? '' : (string)json_encode($body), $env, false);
    return [$r['status'], $r['body'], $r['log']];
};
// The REST answers have the same text (#3730).
foreach ([
    'unversioned, a new image' => ['/fog/image/1/wim/editions', ['name' => 'New', 'index' => 5]],
    'unversioned, a choice' => ['/fog/image/2/wim', ['index' => 5]],
    'v1, a new image' => ['/fog/api/v1/image/1/wim/editions', ['name' => 'New', 'index' => 5]],
] as $what => list($uri, $body)) {
    $seed();
    WimImport::import(1, 1);
    $before = $world();
    list($status, $text) = $http('POST', $uri, $body);
    $t->check(
        "$what, a file that is not verified yet: $status $text",
        409 === $status && false !== strpos($text, substr($pending, 4)) && $before === $world()
    );
}
foreach ([
    'unversioned' => ['PUT', '/fog/image/2', 'imageTypeID'],
    'v1' => ['PATCH', '/fog/api/v1/image/2', 'imageTypeID'],
    'v2' => ['PATCH', '/fog/api/v2/images/2', 'imageTypeId'],
] as $api => list($method, $uri, $type)) {
    $seed();
    $before = $world();
    foreach (['path' => 'win11', $type => 2] as $field => $value) {
        list($status, $body) = $http($method, $uri, [$field => $value]);
        $t->check(
            "$api refuses another $field: $status $body",
            400 === $status && false !== strpos($body, substr($fixed, 4)) && $before === $world()
        );
    }
    list($status, $body) = $http($method, $uri, ['path' => WED_PATH, $type => 1, 'description' => 'mine']);
    $t->check("$api takes the stored values: $status", 200 === $status && 'mine' === $one('SELECT `imageDesc` FROM `images` WHERE `imageID` = 2'));
}
// The General tab reads only its four fields.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wed-token';
$general = static function (array $post) {
    efdRequest('image', 'image-general', $post);
    $GLOBALS['id'] = 2;
    $page = new WedPage();
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? ''), $sent->body['wimFile'] ?? null];
    }
    return [0, '', null];
};
$seed();
$got = $general([
    'image' => 'Win11 Pro N', 'description' => 'n', 'isEnabled' => 'on', 'path' => 'win11', 'os' => '1', 'imagetype' => '2',
    'imagepartitiontype' => '2', 'archID' => '3', 'imagemanage' => '0', 'compress' => '1', 'wimRecovery' => 'on',
    'toReplicate' => 'on'
]);
$after = $pdo->query('SELECT * FROM `images` WHERE `imageID` = 2')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the page saves the four fields, and no other: ' . json_encode($got),
    $got[0] >= 200 && $got[0] < 300 && ['Win11 Pro N', 'n', WED_PATH, '1', '1', '0'] === [
        $after['imageName'], $after['imageDesc'], $after['imagePath'], (string)$after['imageTypeID'], (string)$after['imageArchID'],
        (string)$after['imageReplicate']
    ]
);
// The answer draws the WIM File tab again (#3619). The folder is the owner's.
$t->check('and answers the folder of the owner', ['folder' => "$root/win11", 'nodeName' => 'node1', 'error' => '', 'index' => 2] === $got[2]);
wedDeny([1]);
wedCan('image.*');
$got = $general(['image' => 'Win11 Pro N', 'description' => 'm', 'isEnabled' => 'on']);
$t->check(
    'but not to a user who may not see the owner: ' . json_encode($got),
    $got[0] >= 200 && $got[0] < 300 && ['folder' => '', 'nodeName' => '', 'error' => 'No such image.', 'index' => 2] === $got[2]
);
wedDeny([]);
wedCan('*');
$got = $general(['image' => 'Linux', 'description' => '', 'isEnabled' => 'on']);
$t->check('the page refuses a used name: ' . json_encode($got), $got[0] >= 400 && 'Win11 Pro N' === $one('SELECT `imageName` FROM `images` WHERE `imageID` = 2'));

// ------------------------------------------------- 5. no storage group

$noGroup = '400 Image Win11 Pro uses the WIM file of another image, so it cannot have a storage group.';
// By reflection: phpstan knows this class name as a stub of bootmenu-harness.php.
$addToGroup = static function (array $images) {
    $Group = new StorageGroup(2);
    (new \ReflectionMethod($Group, 'addImage'))->invoke($Group, $images);
    return (new \ReflectionMethod($Group, 'save'))->invoke($Group) ? 'saved' : 'not saved';
};
foreach ([
    'Image::save()' => static function () {
        return (new Image(2))->set('storagegroups', [1])->save() ? 'saved' : 'not saved';
    },
    'Image::addGroup()' => static function () {
        return (new Image(2))->addGroup([1])->save() ? 'saved' : 'not saved';
    },
    'ImageAssociation::save()' => static function () {
        return (new ImageAssociation())->set('imageID', 2)->set('storagegroupID', 1)->save() ? 'saved' : 'not saved';
    },
    'StorageGroup::save()' => static function () use ($addToGroup) {
        return $addToGroup([4, 2]);
    },
] as $what => $call) {
    $seed();
    $before = $world();
    $got = wedAsk($call);
    $t->check("$what refuses it: " . json_encode($got), $noGroup === $got && $before === $world());
}
$seed();
$got = wedAsk(static function () use ($addToGroup) {
    return $addToGroup([4]);
});
$t->check('another image gets the storage group as before: ' . json_encode($got), 'saved' === $got && '1,2' === $one('SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = 4 ORDER BY 1'));
foreach ([
    'unversioned, the image' => ['PUT', '/fog/image/2', ['storagegroups' => [1]]],
    'v1, the image' => ['PATCH', '/fog/api/v1/image/2', ['storagegroups' => [1]]],
    'v2, the image' => ['PATCH', '/fog/api/v2/images/2', ['storageGroupIds' => [1]]],
    'unversioned, the association' => ['POST', '/fog/imageassociation', ['imageID' => 2, 'storagegroupID' => 1]],
    'v1, the association' => ['POST', '/fog/api/v1/imageassociation', ['imageID' => 2, 'storagegroupID' => 1]],
] as $what => list($method, $uri, $body)) {
    $seed();
    $before = $world();
    list($status, $text) = $http($method, $uri, $body);
    $t->check("$what refuses it: $status $text", 400 === $status && false !== strpos($text, substr($noGroup, 4)) && $before === $world());
}
$seed();
$before = $world();
efdRequest('storagegroup', 'storagegroup-image', ['confirmadd' => '1', 'additems' => ['2']]);
$GLOBALS['filter_input_array_fixture'] = ['additems' => ['2']];
$GLOBALS['id'] = 2;
$got = '';
try {
    (new WedGroupPage())->editPost();
} catch (EfdSent $sent) {
    $got = $sent->status . ' ' . ($sent->body['error'] ?? '');
}
$t->check("the storage group page refuses it: $got", 0 === strpos($got, '4') && false !== strpos($got, substr($noGroup, 4)) && $before === $world());

// The readers: _isPrimaryGroup() would save a row.
$seed();
$t->check('getStorageGroup() of an edition is the lowest group', 1 === (int)(new Image(2))->getStorageGroup()->get('id') && 0 === wedGroupRows($pdo));
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 4');
$t->check(
    'an image that is not an edition gets its row as before',
    1 === (int)(new Image(4))->getStorageGroup()->get('id') && '1' === $one('SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = 4')
);
$before = $world();
foreach (['/fog/image/2', '/fog/api/v1/image/2', '/fog/api/v2/images/2', '/fog/image'] as $uri) {
    list($status) = $http('GET', $uri);
    $t->check("GET $uri works, and writes no storage group row: $status", 200 === $status && 0 === wedGroupRows($pdo) && $before === $world());
}
efdRequest('image', '', []);
$GLOBALS['id'] = 2;
ob_start();
(new WedPage())->edit();
$html = (string)ob_get_clean();
$t->check('the page of an edition writes no storage group row', false !== strpos($html, 'Win11 Pro') && 0 === wedGroupRows($pdo) && $before === $world());

// The script writes the size of an import into these two (#3730).
$GLOBALS['id'] = 1;
ob_start();
(new WedPage())->edit();
$html = (string)ob_get_clean();
foreach (['image-note-srvsize', 'image-info-srvsize'] as $id) {
    $t->check("the page shows the size on server in #$id", 1 === preg_match('/id="' . $id . '"[^>]*>\s*7\.00 /', $html));
}

// ------------------------------------------------------- 6. the deletes

$delete = static function ($path, array $ids) {
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'delete';
    $GLOBALS['id'] = $ids[0];
    $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
    $_POST = ['remitems' => $ids, 'andFile' => 1];
    try {
        if ('the page' === $path) {
            (new WedPage())->delete();
        } elseif ('the list' === $path) {
            (new WedPage())->deletemulti();
        } elseif ('the model' === $path) {
            (new Image($ids[0]))->destroy();
        } else {
            Route::deletemass('image', ['id' => $ids]);
        }
    } catch (EfdSent $sent) {
        $text = (string)($sent->body['error'] ?? '');
        return $sent->status . ' ' . (json_decode($text, true)['error'] ?? $text);
    } catch (\Exception $e) {
        $text = $e->getMessage();
        // The router gives its refusal as the body of the answer.
        return $e->getCode() . ' ' . (json_decode($text, true)['error'] ?? $text);
    }
    return '200 ';
};
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
foreach (['the page', 'the list', 'the model', 'the router'] as $path) {
    // The page turns every refusal that is not a 403 into a 400.
    $code = in_array($path, ['the page', 'the list'], true) ? 400 : 409;
    $seed();
    $before = $world();
    $got = $delete($path, [1]);
    $t->check(
        "$path: a delete of the owner of one edition is refused: $got",
        "$code 1 image uses the WIM file of image Win11 Home. Delete it first." === $got && $before === $world()
    );
    $create('Second');
    $before = $world();
    $got = $delete($path, [1]);
    $t->check(
        "$path: a delete of the owner of two editions is refused: $got",
        "$code 2 images use the WIM file of image Win11 Home. Delete them first." === $got && $before === $world()
    );
}
// One request for the owner and its editions (#3730). It must leave what the
// single deletes leave: rows, tasks, copies, events and queued files.
$withTasks = static function () use ($seed, $create, $pdo) {
    $seed();
    $pdo->exec('DELETE FROM `webhookEvents`');
    // A second edition, with an ID and a path that are the same each time.
    $pdo->exec("UPDATE `images` SET `imageID` = 77, `imagePath` = 'wim-edition-00000000000000b7' WHERE `imageID` = " . (int)$create('Second'));
    // Host 1 deploys image 2, which has a schedule. A task of an edition has
    // the owner as its image.
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 2), (2, 'h2', 1), (3, 'h3', 3)");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskWimEditionID`) VALUES'
        . " (8, 'edition', 1, 1, 1, 1, 2), (9, 'other', 3, 1, 1, 3, NULL)"
    );
};
$left = static function () use ($one) {
    return implode('|', [
        $one('SELECT `imageID` FROM `images` ORDER BY 1'),
        $one("SELECT CONCAT_WS(':', `hostID`, COALESCE(`hostImage`, '-')) FROM `hosts` ORDER BY 1"),
        $one("SELECT CONCAT_WS(':', `taskID`, `taskStateID`, COALESCE(`taskImageID`, '-')) FROM `tasks` ORDER BY 1"),
        $one("SELECT CONCAT_WS(':', `doObjectID`, `doName`) FROM `deletedObjects` WHERE `doType` = 'image' ORDER BY `doObjectID`"),
        $one('SELECT `fdqPathName` FROM `fileDeleteQueue` ORDER BY 1'),
        $one("SELECT CONCAT_WS(':', `wevWireName`, JSON_EXTRACT(`wevPayload`, '$.data.imageID')) FROM `webhookEvents` WHERE `wevWireName` = 'image.deleted' ORDER BY 1"),
    ]);
};
foreach (['the list', 'the router'] as $path) {
    $withTasks();
    foreach ([77, 2, 1] as $id) {
        $delete($path, [$id]);
    }
    $single = $left();
    // The task of the edition is canceled, and that of image 3 is not.
    $t->check("$path: the deletes one by one: $single", 0 === strpos($single, '3,4|') && false !== strpos($single, '8:5') && false !== strpos($single, '9:1'));
    foreach ([[1, 2, 77], [2, 77, 1], [77, 1, 2]] as $ids) {
        $withTasks();
        $got = $delete($path, $ids);
        $now = $left();
        $t->check("$path: a delete of " . implode(',', $ids) . " in one request leaves the same: $got $now", '200 ' === $got && $single === $now);
    }
}
// One edition is not in the request.
foreach (['the list' => 400, 'the router' => 409] as $path => $code) {
    foreach ([[1, 2], [2, 1], [2, 1, 3]] as $ids) {
        $withTasks();
        $before = [$world(), $one('SELECT CONCAT_WS(\':\', `taskID`, `taskStateID`) FROM `tasks` ORDER BY 1')];
        $got = $delete($path, $ids);
        $t->check(
            "$path: a delete of " . implode(',', $ids) . " with an edition that stays: $got",
            "$code 1 image uses the WIM file of image Win11 Home. Delete it first." === $got
                && $before === [$world(), $one('SELECT CONCAT_WS(\':\', `taskID`, `taskStateID`) FROM `tasks` ORDER BY 1')]
        );
    }
}
// An owner alone, beside a pair that can go, refuses the pair too.
$seed();
$pdo->exec("UPDATE `images` SET `imageWimAppliedBytes` = 5, `imageGeneration` = 4 WHERE `imageID` = 4");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageEngine`, `imageWimSourceID`)'
    . " VALUES (6, 'Of Captured', 'wim-edition-00000000000000a6', 1, 1, 'wim', 4)"
);
$before = $world();
$got = $delete('the router', [1, 2, 4]);
$t->check("the refusal names the image that cannot go: $got", '409 1 image uses the WIM file of image Captured. Delete it first.' === $got && $before === $world());
$got = $delete('the router', [6, 1, 4, 2]);
$t->check("two WIM files with all their images go in one request: $got", '200 ' === $got && '3' === $one('SELECT `imageID` FROM `images`'));
// An edition that cannot be deleted alone cannot go with its owner.
$seed();
$pdo->exec('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 2');
$before = $world();
foreach (['the list', 'the router'] as $path) {
    $alone = $delete($path, [2]);
    $got = $delete($path, [1, 2]);
    $t->check("$path: a protected edition: $got", $alone === $got && 0 === strpos($got, '4') && $before === $world());
}
// The owner has an open deployment of a stored generation.
$seed();
$pdo->exec("INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaNodeID`) VALUES (7, 1, 1)");
$pdo->exec("INSERT INTO `imageDeploySources` (`idsID`, `idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsState`) VALUES (1, 7, 'task', 8, 'ready')");
$before = $world();
$got = $delete('the router', [1, 2]);
$t->check("an open deployment refuses the set as it refuses one image: $got", 0 === strpos($got, '409') && $before === $world() && $got === $delete('the router', [1]));
$pdo->exec('DELETE FROM `imageDeploySources`');
// Out of scope: the page ends the request, and the router counts it.
$page = static function (array $ids, array $deny) use ($database) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['WED_DELETE_DB' => $database, 'WED_DELETE' => (string)json_encode(['ids' => $ids, 'deny' => $deny])] + getenv()
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    return $out;
};
$seed();
$before = $world();
foreach ([
    'the edition is hidden, and is in the request' => [[1, 2], [2]],
    'the edition is hidden, and is first in the request' => [[2, 1], [2]],
    'the owner is hidden' => [[2, 1], [1]],
] as $what => list($ids, $deny)) {
    $got = $page($ids, $deny);
    $t->check(
        "the list, $what: $got",
        '{"error":"You do not have permission to perform this action."}WED:403' === $got && $before === $world()
    );
}
$got = $page([1], [2]);
$t->check(
    "the list, the edition is hidden, and is not in the request: $got",
    false !== strpos($got, '1 image uses the WIM file of image Win11 Home. Delete it first.') && false === strpos($got, 'Win11 Pro')
        && 'WED:409' === substr($got, -7) && $before === $world()
);
$got = $page([1, 2], []);
$t->check("the list, a user with no * who sees both: $got", 'WED:200' === substr($got, -7) && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
$seed();
$before = $world();
wedDeny([2]);
wedCan('image.*');
$got = $delete('the router', [1, 2]);
$t->check(
    "the router, a hidden edition in the request counts, with no name: $got",
    '409 1 image uses the WIM file of image Win11 Home. Delete it first.' === $got && $before === $world()
);
// The user does not see the edition, and it counts all the same.
$seed();
wedDeny([2]);
wedCan('image.*');
$got = $delete('the router', [1]);
$t->check("an edition out of scope counts, and has no name in the text: $got", 0 === strpos($got, '409 1 image') && false === strpos($got, 'Win11 Pro'));
foreach (['/fog/image/1' => 409, '/fog/api/v1/image/1' => 409, '/fog/api/v2/images/1' => 409] as $uri => $want) {
    $seed();
    $before = $world();
    list($status, $body) = $http('DELETE', $uri);
    $t->check("DELETE $uri: $status $body", $want === $status && false !== strpos($body, 'Delete it first.') && $before === $world());
}
// The edition is made between the count and the delete: the key refuses it.
$seed();
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
list($status, $body) = $http('DELETE', '/fog/image/1', '', [
    'SNAP_RACE_MATCH' => '/^\s*DELETE FROM `images`/i',
    'SNAP_RACE_SQL' => 'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageDesc`, `imageTypeID`, `imagePartitionTypeID`, `imageEngine`,'
        . " `imageWimSourceID`) VALUES (2, 'Late', 'wim-edition-late', '', 1, 1, 'wim', 1)",
]);
$t->check(
    "an edition that is made during the delete of its owner: $status $body",
    $status >= 400 && '1' === $one('SELECT COUNT(*) FROM `images` WHERE `imageID` = 1')
        && '0' === $one('SELECT COUNT(*) FROM `images` `e` LEFT JOIN `images` `o` ON `o`.`imageID` = `e`.`imageWimSourceID`'
            . ' WHERE `e`.`imageWimSourceID` IS NOT NULL AND `o`.`imageID` IS NULL')
);
foreach (['the page', 'the list'] as $path) {
    $seed();
    $got = $delete($path, [2]);
    $queued = $one('SELECT `fdqPathName` FROM `fileDeleteQueue`');
    $t->check(
        "$path: a delete of the edition with its files queues only its own path: $got '$queued'",
        0 === strpos($got, '200') && in_array(trim($queued, '/'), ['', WED_PATH], true) && '1,3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1')
    );
    $t->check("$path: the folder of the owner is not in the queue", false === strpos($queued, 'win11') && is_file($file));
    $got = $delete('the router', [1]);
    $t->check("$path: the owner can go then: $got", '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
}

// ------------------------------------------ 7. a restore of an edition

$bin = static function ($imageID = 2) use ($pdo) {
    return (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'image' AND `doObjectID` = $imageID")->fetchColumn();
};
$restore = static function ($imageID = 2) use ($bin) {
    $entry = $bin($imageID);
    return wedAsk(static function () use ($entry) {
        RecycleBin::changeObject($entry, true);
        return 'restored';
    });
};
$seed();
$delete('the router', [2]);
$t->check('a deleted edition is in Recently Deleted', $bin() > 0);
$got = $restore();
$t->check("a restore puts it back, with its owner: $got", 'restored' === $got && [1, 2, 20000000000, 4] === $row(2) && 2 === $current() && 0 === wedGroupRows($pdo));
$delete('the router', [2]);
WimImport::import(1, 1);
$got = $restore();
$t->check("after a new import of the owner, the restored edition is not current: $got", 'restored' === $got && 0 === $current());
$hidden = '409 Not restored: the image that holds its WIM file no longer exists or is outside your scope.';
$seed();
$delete('the router', [2]);
wedDeny([1]);
wedCan('image.*');
$got = $restore();
$t->check("an owner out of scope refuses the restore, with no ID: $got", $hidden === $got && '1,3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
wedDeny([]);
wedCan('*');
$got = $delete('the router', [1]);
$t->check("an edition in Recently Deleted does not block a delete of the owner: $got", 0 === strpos($got, '200') && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
$got = $restore();
$t->check("an owner that is gone refuses the restore: $got", $hidden === $got && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));

// A set that one request deleted (#3730). Recently Deleted restores one item
// at a time: the owner first, then its editions.
$seed();
$got = $delete('the list', [1, 2]);
$t->check("the set is deleted: $got", '200 ' === $got && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
$got = $restore();
$t->check("the edition before its owner is refused with the reason: $got", $hidden === $got && '3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
$got = $restore(1);
$t->check("the owner is restored: $got", 'restored' === $got && '1,3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1'));
$got = $restore();
$t->check("then the edition, and it is current: $got", 'restored' === $got && [1, 2, 20000000000, 4] === $row(2) && 2 === $current() && 0 === wedGroupRows($pdo));

// ------------------------------- 8. the lists, and the Storage Report

$seed();
$t->check('the sources of the group have no edition', [1, 3, 4] === ImageSource::sourceImageIDs(1));
// The image pass of the replicator, which is the third of its cycle.
$service = (new \ReflectionClass(\FOG\Service\SyncReplicator::class))->newInstanceWithoutConstructor();
$passes = new \ReflectionMethod(\FOG\Service\SyncReplicator::class, 'descriptors');
$pass = new \ReflectionProperty(\FOG\Service\FOGReplicator::class, '_current');
$items = new \ReflectionMethod(\FOG\Service\FOGReplicator::class, '_itemsToReplicate');
if (PHP_VERSION_ID < 80100) {
    $passes->setAccessible(true);
    $pass->setAccessible(true);
    $items->setAccessible(true);
}
$pass->setValue($service, array_column($passes->invoke($service), null, 'route')['image']);
ob_start();
$replicated = array_map('intval', array_values((array)$items->invoke($service, 1)));
ob_end_clean();
sort($replicated);
$t->check('the replicator has no edition: ' . json_encode($replicated), [1, 3, 4] === $replicated);
$at = array_column((new \ReflectionMethod(StorageNode::class, 'itemsAt'))->invoke(null, 'image', 1, '127.0.0.1', $root), 'path', 'id');
$t->check('itemsAt() has the edition with its own path only: ' . json_encode($at), WED_PATH === ($at[2] ?? '') && 'win11' === ($at[1] ?? ''));
$delete('the router', [2]);
$needs = static function ($path) use ($root) {
    $read = [];
    return RecycleBin::itemNeedingAt('image', $path, 1, '127.0.0.1', $root, $read);
};
$t->check(
    'an edition in Recently Deleted keeps its own path only',
    null === $needs('win11') && null === $needs('cap') && 2 === (int)($needs(WED_PATH)['id'] ?? 0)
);

$report = static function () {
    $from = new \DateTimeImmutable('-1 year');
    $to = new \DateTimeImmutable('+1 day');
    return [
        StorageStats::sizeByGroup($from, $to), StorageStats::largest($from, $to), StorageStats::addedPerDay($from, $to),
        StorageStats::images($from, $to), StorageStats::totals($from, $to)
    ];
};
$seed();
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
$before = $report();
$t->check('the Storage Report has the three images', 3 === $before[4]['images'] && 0 === $before[4]['notReplicated']);
$id = $create();
$t->check('the Storage Report has the same numbers after a create', is_int($id) && $before === $report());

$t->finish();
