<?php
/**
 * A protected image or snapin is not deleted by a request that names it.
 *
 * Three paths, through the real page or the real router: the UI single
 * delete (FOGPage::delete()), the UI mass delete (FOGPage::deletemulti()),
 * both with "and file", and REST DELETE /{class}/{id} (Route::delete()). A
 * mass delete with one protected item is refused whole. A refusal deletes
 * nothing and queues no file. The model and Route::deletemass() are refused
 * too (#3158).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_protdel_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/protected-delete-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Items\User;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP protected delete: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
$pdo = efdBoot('protdel');
$t = new FogChecks();

class PdlImage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}
class PdlSnapin extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;
}

// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = 'pdl-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'pdl-token';
$pdo->exec("SET SESSION sql_mode = ''");
// The page loads the image with its type, partition type and OS.
$pdo->exec("INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')");
$pdo->exec(
    'INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'part', 'all')"
);
$pdo->exec("INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'os')");

// Items 1 and 3 are free, item 2 is protected.
$seed = static function () use ($pdo) {
    foreach (['images', 'imageGroupAssoc', 'snapins', 'snapinGroupAssoc', 'fileDeleteQueue'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,'
        . " `imageOSID`, `imageProtect`) VALUES (1, 'i1', 'p1', 1, 1, 1, 0), (2, 'i2', 'p2', 1, 1, 1, 1), (3, 'i3', 'p3', 1, 1, 1, 0)"
    );
    $pdo->exec(
        'INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `snapinProtect`)'
        . " VALUES (1, 's1', 'p1', 0), (2, 's2', 'p2', 1), (3, 's3', 'p3', 0)"
    );
    $pdo->exec(
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1), (3, 1, 1)'
    );
    $pdo->exec(
        'INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (1, 1, 1), (2, 1, 1), (3, 1, 1)'
    );
};
$list = static function ($sql) use ($pdo) {
    return implode(',', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$delete = static function ($path, $class, array $ids) {
    $node = strtolower($class);
    try {
        if ('rest' === $path) {
            Route::delete($node, $ids[0]);
        } elseif ('deletemass' === $path) {
            Route::deletemass($node, ['id' => $ids]);
        } elseif ('model' === $path) {
            'Image' === $class ? (new Image($ids[0]))->destroy() : (new Snapin($ids[0]))->destroy();
        } else {
            efdRequest($node, '', []);
            $GLOBALS['sub'] = 'delete';
            $GLOBALS['id'] = $ids[0];
            $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
            $_POST = ['remitems' => $ids, 'andFile' => 1];
            $page = 'Image' === $class ? new PdlImage() : new PdlSnapin();
            'ui-single' === $path ? $page->delete() : $page->deletemulti();
        }
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (string)json_encode($sent->body)];
    } catch (\Exception $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [200, ''];
};

$left = [
    'Image' => 'SELECT `imageID` FROM `images` ORDER BY `imageID`',
    'Snapin' => 'SELECT `sID` FROM `snapins` ORDER BY `sID`',
];
$queue = 'SELECT `fdqPathName` FROM `fileDeleteQueue` ORDER BY `fdqID`';
// Whether the queue holds these paths ("p1" or "p1@<group>") and no other.
// An image queues the two names of a copy a capture kept beside it too (#3494).
$holds = static function ($class, $want, $got) {
    $want = '' === $want ? [] : explode(',', $want);
    $got = '' === $got ? [] : explode(',', $got);
    sort($want);
    sort($got);
    return $want === $got;
};
// The UI answers 400 for a refusal that is not a 403 (FOGPagePost::failureCode()).
$refused = ['ui-single' => 400, 'ui-mass' => 400, 'rest' => 409];
foreach ($left as $class => $sql) {
    foreach ($refused as $path => $want) {
        $seed();
        list($status, $text) = $delete($path, $class, 'ui-mass' === $path ? [1, 2] : [2]);
        $t->check(
            "$class, $path: a protected item is refused with $want, got $status $text",
            $want === $status && false !== strpos($text, 'Unable to remove protected items')
        );
        $t->check("$class, $path: a refusal deletes nothing and queues no file", '1,2,3' === $list($sql) && '' === $list($queue));
        $seed();
        list($status, $text) = $delete($path, $class, 'ui-mass' === $path ? [1, 3] : [1]);
        $t->check(
            "$class, $path: items that are not protected are deleted, got $status $text",
            200 === $status && ('ui-mass' === $path ? '2' : '2,3') === $list($sql)
            && $holds($class, ['ui-single' => 'p1', 'ui-mass' => 'p1,p3', 'rest' => ''][$path], $list($queue))
        );
    }
}

// The toast writes the message as text, so the name in it is not escaped.
$odd = 'R&D <b>1</b>';
$seed();
$pdo->prepare('UPDATE `images` SET `imageName` = ? WHERE `imageID` = 1')->execute([$odd]);
list($status, $text) = $delete('ui-single', 'Image', [1]);
$t->check(
    "a delete names the item as typed, got $status $text",
    200 === $status && 'Successfully deleted: ' . $odd === (json_decode($text, true)['msg'] ?? null)
);

// A stored path that FOG refuses to delete: the refusal names the item as typed too.
$seed();
$pdo->prepare('UPDATE `images` SET `imageName` = ?, `imagePath` = ? WHERE `imageID` = 1')->execute([$odd, 'a/../b']);
list($status, $text) = $delete('ui-single', 'Image', [1]);
$t->check(
    "a refused path names the item as typed, got $status $text",
    400 === $status && 0 === strpos((string)(json_decode($text, true)['error'] ?? ''), $odd . ': ')
);

// A protected flag that cannot be read refuses.
$seed();
$pdo->exec('ALTER TABLE `images` CHANGE `imageProtect` `gone` MEDIUMINT NOT NULL DEFAULT 0');
list($got) = $delete('rest', 'Image', [1]);
$pdo->exec('ALTER TABLE `images` CHANGE `gone` `imageProtect` MEDIUMINT NOT NULL DEFAULT 0');
$t->check("a flag that cannot be read refuses, got $got", 406 === $got && '1,2,3' === $list($left['Image']));

// A delete that fails queues no file: the item still needs it.
$real = FogTestHarness::getStatic('FOGBase', 'DB');
$stuck = new class extends \FOG\Db\PDODB {
    public function query($sql, $data = [], $paramvals = [])
    {
        $sql = preg_replace('/^(\s*DELETE\s.*?FROM\s+)`(images|snapins)`/is', '$1`nosuch`', (string)$sql, 1, $hit);
        $GLOBALS['deletesFailed'] += $hit;
        return parent::query($sql, $data, $paramvals);
    }
};
foreach ($left as $class => $sql) {
    foreach (['ui-single', 'ui-mass'] as $path) {
        $seed();
        $GLOBALS['deletesFailed'] = 0;
        FogTestHarness::setStatic('FOGBase', 'DB', $stuck);
        list($status) = $delete($path, $class, [1]);
        FogTestHarness::setStatic('FOGBase', 'DB', $real);
        $t->check(
            "$class, $path: a failed delete queues no file, got $status, {$GLOBALS['deletesFailed']} deletes, left {$list($sql)}, queue {$list($queue)}",
            0 < $GLOBALS['deletesFailed'] && '1,2,3' === $list($sql) && '' === $list($queue)
        );
    }
}

// What "and file" queues: the path and the storage group of each file.
$pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$rows = "SELECT CONCAT(`fdqPathName`, '@', `fdqStorageGroupID`) FROM `fileDeleteQueue` ORDER BY 1";
foreach (['Image' => ['images', 'imagePath', 'imageID', 'imageGroupAssoc', 'igaImageID', 'igaStorageGroupID'],
    'Snapin' => ['snapins', 'sFilePath', 'sID', 'snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID']
] as $class => list($table, $path, $key, $assoc, $item, $group)) {
    foreach (['ui-single' => [1], 'ui-mass' => [1, 3]] as $how => $ids) {
        $rest = 'ui-mass' === $how ? 'p3@1' : '';
        $gone = 'ui-mass' === $how ? '2' : '2,3';
        foreach (
            [
                'a slash in front is dropped' => ["UPDATE `$table` SET `$path` = '/p1' WHERE `$key` = 1", $gone, "p1@1,$rest"],
                'no path, no file' => ["UPDATE `$table` SET `$path` = '' WHERE `$key` = 3", $gone, 'p1@1'],
                'no group row means the lowest group' => ["DELETE FROM `$assoc`", $gone, "p1@1,$rest"],
                'a path outside the storage folder refuses first' => ["UPDATE `$table` SET `$path` = '../p1' WHERE `$key` = 1", '1,2,3', ''],
            ] as $label => list($change, $left2, $want)
        ) {
            $seed();
            $pdo->exec($change);
            list($status, $text) = $delete($how, $class, $ids);
            $t->check(
                "$class, $how: $label, got $status $text, left {$list($left[$class])}, queue {$list($rows)}",
                $left2 === $list($left[$class]) && $holds($class, trim($want, ','), $list($rows))
                && ('1,2,3' === $left2 ? 400 : 200) === $status
                // The refusal names the item: many can be selected.
                && ('1,2,3' !== $left2 || false !== strpos($text, 'Image' === $class ? 'i1: ' : 's1: '))
            );
        }
        // A read that fails refuses before anything is deleted.
        $seed();
        $pdo->exec("RENAME TABLE `$assoc` TO `assocAway`");
        list($status, $text) = $delete($how, $class, $ids);
        $pdo->exec("RENAME TABLE `assocAway` TO `$assoc`");
        $t->check(
            "$class, $how: a failed read deletes nothing, got $status, left {$list($left[$class])}",
            200 !== $status && '1,2,3' === $list($left[$class]) && '' === $list($rows)
        );
        // A queue that cannot be written: the delete rolls back (#3158).
        $seed();
        $pdo->exec('RENAME TABLE `fileDeleteQueue` TO `fdqAway`');
        list($status, $text) = $delete($how, $class, $ids);
        $pdo->exec('RENAME TABLE `fdqAway` TO `fileDeleteQueue`');
        $t->check(
            "$class, $how: a queue that fails refuses the delete, got $status $text",
            200 !== $status && '1,2,3' === $list($left[$class])
        );
    }
    // An item that isValid() refuses is deleted, so its file goes too.
    $seed();
    $pdo->exec('Image' === $class
        ? 'UPDATE `images` SET `imageOSID` = NULL, `imageTypeID` = 0 WHERE `imageID` = 3'
        : "UPDATE `snapins` SET `sName` = '' WHERE `sID` = 3");
    $delete('ui-mass', $class, [1, 3]);
    $t->check("$class: an incomplete item queues its file, got {$list($rows)}", $holds($class, 'p1@1,p3@1', $list($rows)));
    // Two items with one path, on two groups: both copies go.
    $seed();
    $pdo->exec("UPDATE `$table` SET `$path` = 'p1' WHERE `$key` = 3");
    $pdo->exec("UPDATE `$assoc` SET `$group` = 2 WHERE `$item` = 3");
    $delete('ui-mass', $class, [1, 3]);
    $t->check("$class: one path on two groups queues both, got {$list($rows)}", $holds($class, 'p1@1,p1@2', $list($rows)));
}

// Internal paths, with no user. Every delete runs the check (#3158).
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
foreach ($left as $class => $sql) {
    foreach (['model', 'deletemass'] as $path) {
        $seed();
        list($status, $text) = $delete($path, $class, [2]);
        $t->check("$class, $path: an internal delete of a protected item is refused, got $status $text", 409 === $status && '1,2,3' === $list($sql));
    }
}

$t->finish();
