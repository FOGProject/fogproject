<?php
/**
 * An image that FOG moves to another storage pool stays as it is (#3128).
 *
 * `imageOnNode.ionMoving` is the fence of an image on one storage node. Nothing
 * in FOG sets it yet, so a plain UPDATE does it here.
 *
 *  1. Each delete of the image is refused, and so is a mass delete with it.
 *  2. A new path is refused. A save of another field works.
 *  3. The pool that holds the image cannot be turned off.
 *  4. A restored image has no fence, and a restored storage node has none.
 *
 * tests/deploy-pool-admission-db.test.php has the deploys.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-move-fence-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image move fence: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Router\Route;
use FOG\Util\StoragePaths;

/** The text of a delete. It names no image and no storage node. */
const IMF_DELETE = 'FOG moves the files of an image to another storage pool. Wait until the move is done, then delete the image.';
/** The text of a new path. */
const IMF_PATH = 'FOG moves the files of this image to another storage pool. Change the path when the move is done.';
/** The text of a pool that is turned off. */
const IMF_POOL = 'FOG moves the files of an image in this storage pool. Turn off the pool when the move is done.';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('image-move-fence-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
wedRig();
wedOnline();
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$root = wedRoot();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
// Recently Deleted keeps the rows that an installed foreign key deletes.
$pdo->exec(
    'ALTER TABLE `imageOnNode` ADD CONSTRAINT `fk_imageOnNode_ionImageID` FOREIGN KEY (`ionImageID`)'
    . ' REFERENCES `images` (`imageID`) ON DELETE CASCADE'
);
$other = wsafePdo($database);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'imf-token';

/** The real image page, with its constructor. Only the request is a stand-in. */
class ImfPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** The real edit page of image 3. */
class ImfEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
        $GLOBALS['id'] = 3;
        parent::__construct();
    }
}

/**
 * The world of wedSeed(). Node 1 has its own folder as the default pool 6, and
 * the pool 7, which holds the images 3 and 4. $moving: does image 3 move?
 */
$seed = static function (bool $moving = true) use ($pdo, $root) {
    $pdo->exec('DELETE FROM `imageOnNode`');
    $pdo->exec('DELETE FROM `storageNodePaths`');
    wedSeed($pdo, $root);
    file_put_contents("$root/linux/d1p1.img", 'the files');
    $pdo->prepare(
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpDefault`, `snpFilesystemUUID`)'
        . " VALUES (6, 1, ?, ?, 1, NULL), (7, 1, '/pool', '/pool', NULL, 'abcd-1234')"
    )->execute([$root, $root]);
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES (3, 1, 7, ' . (int)$moving . '), (4, 1, 7, 0)');
};
$one = static function ($statement) use ($other) {
    return implode(',', array_map('strval', $other->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
// Every row that a refusal must not change, and the file of image 3.
$world = static function () use ($other, $root) {
    $all = ['file' => @file_get_contents("$root/linux/d1p1.img")];
    foreach (['images', 'imageGroupAssoc', 'imageOnNode', 'storageNodePaths', 'imageVerifications', 'fileDeleteQueue', 'fileDeleteTargets', 'deletedObjects'] as $table) {
        $all[$table] = $other->query("SELECT * FROM `$table` ORDER BY 1, 2")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$http = static function ($method, $uri, array $body = []) use ($database) {
    $env = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, [] === $body ? '' : (string)json_encode($body), $env, false);
    return [(int)$r['status'], (string)$r['body']];
};
$short = static function ($got) {
    return substr((string)json_encode($got), 0, 300);
};

// ------------------------------------------------------------ 1. a delete

$delete = static function ($path, array $ids) use ($http) {
    if (false !== strpos($path, '%d')) {
        return $http('DELETE', sprintf($path, $ids[0]));
    }
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'delete';
    $GLOBALS['id'] = $ids[0];
    $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
    $_POST = ['remitems' => $ids, 'andFile' => 1];
    try {
        if ('the page' === $path) {
            (new ImfPage())->delete();
        } elseif ('the list' === $path) {
            (new ImfPage())->deletemulti();
        } elseif ('the model' === $path) {
            (new Image($ids[0]))->destroy();
        } else {
            Route::deletemass('image', ['id' => $ids]);
        }
    } catch (EfdSent $sent) {
        return [$sent->status, (string)json_encode($sent->body)];
    } catch (\Exception $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [200, ''];
};
$left = 'SELECT `imageID` FROM `images` ORDER BY 1';
// The page turns each refusal that is not a 403 into a 400.
foreach ([
    'the page' => 400, 'the list' => 400, 'the model' => 409, 'the router' => 409,
    '/fog/image/%d' => 409, '/fog/api/v1/image/%d' => 409, '/fog/api/v2/images/%d' => 409,
] as $path => $code) {
    $seed();
    $before = $world();
    $got = $delete($path, [3]);
    $t->check(
        "1 $path, an image that moves: refused, and nothing is deleted or queued: " . $short($got),
        $code === $got[0] && false !== strpos($got[1], IMF_DELETE) && $before === $world()
    );
    $seed(false);
    $got = $delete($path, [3]);
    $t->check("1 $path, no move: deleted as before: " . $short([$got, $one($left)]), $got[0] < 300 && '1,2,4' === $one($left));
}
foreach (['the list' => 400, 'the router' => 409] as $path => $code) {
    foreach ([[3, 4], [4, 3]] as $ids) {
        $seed();
        $before = $world();
        $got = $delete($path, $ids);
        $t->check(
            "1 $path, " . implode(' and ', $ids) . ', 3 moves: none is deleted: ' . $short($got),
            $code === $got[0] && false !== strpos($got[1], IMF_DELETE) && $before === $world()
        );
    }
}
$seed();
$got = $delete('the router', [4]);
$t->check('1 another image is deleted while image 3 moves: ' . $short($got), 200 === $got[0] && '1,2,3' === $one($left));

// ---------------------------------------------------------- 2. a new path

$path = static function () use ($one) {
    return $one("SELECT CONCAT_WS('|', `imagePath`, `imageDesc`) FROM `images` WHERE `imageID` = 3");
};
$save = static function (array $fields) {
    return wedAsk(static function () use ($fields) {
        $Image = new Image(3);
        foreach ($fields as $field => $value) {
            $Image->set($field, $value);
        }
        return (bool)$Image->save();
    });
};
$seed();
$got = $save(['path' => 'moved', 'description' => 'mine']);
$t->check('2 the model, a new path: refused, and nothing is saved: ' . $short([$got, $path()]), '409 ' . IMF_PATH === $got && 'linux|' === $path());
$got = $save(['path' => 'linux', 'description' => 'mine']);
$t->check('2 the model, the same path and a description: saved: ' . $short([$got, $path()]), true === $got && 'linux|mine' === $path());
$seed(false);
$got = $save(['path' => 'moved']);
$t->check('2 the model, no move: a new path is saved as before: ' . $short([$got, $path()]), true === $got && 'moved|' === $path());
foreach (['unversioned' => '/fog/image/3', 'v1' => '/fog/api/v1/image/3', 'v2' => '/fog/api/v2/images/3'] as $version => $uri) {
    $seed();
    $got = $http('PATCH', $uri, ['path' => 'moved', 'description' => 'mine']);
    $t->check("2 $version, a new path is a 409: " . $short([$got, $path()]), 409 === $got[0] && false !== strpos($got[1], IMF_PATH) && 'linux|' === $path());
    $got = $http('PATCH', $uri, ['description' => 'mine']);
    $t->check("2 $version, a description is saved: " . $short([$got[0], $path()]), 200 === $got[0] && 'linux|mine' === $path());
}
// The form of the General tab as the page shows it now, and its baseline.
$form = static function () {
    $post = [];
    foreach (efdForms(efdParse(efdRender(ImfEditPage::class, 'image')), 'image') as list($tab, $element)) {
        if ('image-general' === $tab) {
            $post = efdDefaults(efdElements($element));
        }
    }
    $post['fog_base'] = json_encode(['id' => 3] + efdBaseline(ImfEditPage::class, 'image'));
    return $post;
};
$post = static function (array $fields) {
    return efdPost(ImfEditPage::class, 'image', 'image-general', efdBrowserPost($fields));
};
$seed();
$fields = $form();
$got = $post(['path' => 'moved', 'description' => 'mine'] + $fields);
$t->check('2 the page, a new path: refused, and nothing is saved: ' . $short([$got, $path()]), [400, IMF_PATH] === $got && 'linux|' === $path());
$pdo->exec("UPDATE `images` SET `imagePath` = 'other' WHERE `imageID` = 3");
$got = $post(['description' => 'mine'] + $fields);
$t->check('2 an old page that did not touch the path: saved: ' . $short([$got, $path()]), 202 === $got[0] && 'other|mine' === $path());

// ------------------------------------------------- 3. the pool of the image

$off = static function (int $poolID) {
    return wedAsk(static function () use ($poolID) {
        return StoragePaths::changePool(1, $poolID, ['enabled' => false]);
    });
};
$seed();
$before = $world();
$got = $off(7);
$t->check('3 the pool of an image that moves stays on: ' . $short($got), '409 ' . IMF_POOL === $got && $before === $world());
$pdo->exec("INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`) VALUES (8, 1, '/pool8', '/pool8', 'abcd-1234')");
$got = $off(8);
$t->check('3 another pool can be turned off: ' . $short($got), ['enabled' => [1, 0]] === $got);
$seed(false);
$got = $off(7);
$t->check('3 no move: the pool is turned off as before: ' . $short($got), ['enabled' => [1, 0]] === $got);

// ------------------------------------------------------------ 4. a restore

// A delete is refused during a move, so the fence goes into the saved copy by hand.
$seed(false);
$delete('the router', [3]);
$copy = json_decode($one('SELECT `doSnapshot` FROM `deletedObjects`'), true);
$isKept = isset($copy['tables']['imageOnNode'][0]['ionMoving']);
$copy['tables']['imageOnNode'][0]['ionMoving'] = 1;
$pdo->prepare('UPDATE `deletedObjects` SET `doSnapshot` = ?')->execute([json_encode($copy)]);
$id = (int)$one('SELECT `doID` FROM `deletedObjects`');
$got = wedAsk(static function () use ($id) {
    return 'image' === RecycleBin::changeGeneric($id, true, 'image')['type'];
});
$places = $one("SELECT CONCAT_WS(':', `ionImageID`, `ionPathID`, `ionMoving`) FROM `imageOnNode` ORDER BY 1");
$t->check('4 a restored image is in its pool, with no fence: ' . $short([$isKept, $got, $places]), $isKept && true === $got && '3:7:0,4:7:0' === $places);

// A storage node can be deleted during a move, so its saved copy has the fence.
foreach (['storageNodePaths' => 'snpNodeID', 'imageOnNode' => 'ionNodeID'] as $table => $column) {
    $pdo->exec(
        "ALTER TABLE `$table` ADD CONSTRAINT `fk_{$table}_$column` FOREIGN KEY (`$column`)"
        . ' REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE'
    );
}
$seed();
$pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 1');
$got = $http('DELETE', '/fog/storagenode/1');
$copy = json_decode($one('SELECT `doSnapshot` FROM `deletedObjects`'), true);
$isKept = [1, 1] === array_map('intval', array_column($copy['tables']['imageOnNode'] ?? [], 'ionMoving'));
$t->check(
    '4 a storage node is deleted during a move, and the copy has the fence: ' . $short($got),
    $got[0] < 300 && $isKept && '' === $one('SELECT `ionImageID` FROM `imageOnNode`')
);
$id = (int)$one('SELECT `doID` FROM `deletedObjects`');
$got = wedAsk(static function () use ($id) {
    return 'storagenode' === RecycleBin::changeGeneric($id, true, 'storagenode')['type'];
});
$places = $one("SELECT CONCAT_WS(':', `ionImageID`, `ionPathID`, `ionMoving`) FROM `imageOnNode` ORDER BY 1");
$t->check('4 a restored storage node has its images, with no fence: ' . $short([$got, $places]), true === $got && '3:7:0,4:7:0' === $places);

$t->finish();
