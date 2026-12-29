<?php
/**
 * A site-bounded user cannot delete an image that a host outside their sites
 * uses (#3299).
 *
 * THE RISK. Deleting an image clears hostImage on every host that uses it,
 * cancels its tasks and boot PINs, and with "and file" queues its files for
 * deletion. Images carry no site, so a user bound to one site could do all of
 * that to the hosts of every other site.
 *
 * THE RULE (2026-12-22). The delete is refused with a 409 that names the
 * count: "<n> hosts outside your sites use this image.", or "use these
 * images." for a delete of several. A host counts when it uses the image or
 * has an active (queued or in progress) task for it, because the cascade
 * cancels that task. A caller with no boundary ('*', or no sites) is never
 * refused. A mass delete with one refused image is refused whole, as the
 * #2713 group delete is.
 *
 * THE WORLD. Site 10 holds hosts 1 and 4. Site 20 holds hosts 2 and 3. User 1
 * is bound to site 10, or holds '*'.
 *  - image 1 is used by host 1 (site 10) and hosts 2 and 3 (site 20), and
 *    task 1 (host 2) is queued on it;
 *  - image 2 is used by host 4 (site 10) only;
 *  - image 3 is used by host 2 (site 20) only.
 * Every image is in storage group 1, so "and file" queues one file delete.
 *
 * Each path, through the real page or the real router: the UI single delete
 * (FOGPage::delete(), with "and file"), the UI mass delete
 * (FOGPage::deletemulti(), with "and file"), REST DELETE /image/{id}
 * (Route::delete()), the REST mass delete (Route::deletemass()) and the
 * model (Image::destroy()). Each refused case holds that no row changed.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_imagedelscope_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-delete-scope-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image delete scope DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';

$pdo = efdBoot('imagedelscope');
$t = new FogChecks();

class IdsImage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
// delete() calls FOGBase::checkAuthAndCSRF() itself, which the page stub
// does not reach, so a real token goes with the request.
$_SESSION['_csrf_token'] = 'ids-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'ids-token';

const IDS_BOUNDED = ['image.view', 'image.delete', 'host.view', 'task.view'];

/**
 * Acts as user 1: bound to site 10, or holding '*'.
 *
 * @param bool $bounded true for the site 10 user
 *
 * @return void
 */
function idsAs($bounded)
{
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [1 => $bounded ? IDS_BOUNDED : ['*']]
    );
    \FOG\Auth\SiteScope::forgetCaches();
}

/**
 * Put the whole world back, so each case starts the same.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function idsSeed(\PDO $pdo)
{
    foreach ([
        'images', 'imageGroupAssoc', 'hosts', 'tasks', 'sites',
        'siteUserMembers', 'siteHostMembers', 'fileDeleteQueue',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, '
        . '`imagePartitionTypeID`, `imageOSID`) VALUES '
        . "(1, 'ids-shared', 'idsshared', 1, 1, 1), (2, 'ids-own', 'idsown', 1, 1, 1), "
        . "(3, 'ids-other', 'idsother', 1, 1, 1)"
    );
    $pdo->exec(
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
        . 'VALUES (1, 1, 1), (2, 1, 1), (3, 1, 1)'
    );
    $pdo->exec(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES '
        . "(1, 'ids-h1', 1), (2, 'ids-h2', 1), (3, 'ids-h3', 1), (4, 'ids-h4', 2), "
        . "(5, 'ids-h5', 3)"
    );
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'ids-a'), (20, 'ids-b')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
    $pdo->exec(
        'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES '
        . '(10, 1), (10, 4), (20, 2), (20, 3), (20, 5)'
    );
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskImageID`, `taskStateID`, `taskTypeID`) '
        . 'VALUES (1, 2, 1, 1, 1)'
    );
    \FOG\Auth\SiteScope::forgetCaches();
}

// The page loads image 1 by id, and the load joins its type, partition type
// and OS: without the rows the join empties imageTypeID and the image is not
// valid. Never deleted, so seeded once.
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'ids-type', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) '
    . "VALUES (1, 'ids-part', 'all')"
);
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'ids-os')");

/**
 * Every row the delete could change, so a case can prove "nothing changed".
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function idsState(\PDO $pdo)
{
    $state = [];
    foreach ([
        'images' => 'SELECT `imageID` FROM `images` ORDER BY `imageID`',
        'hosts' => 'SELECT CONCAT(`hostID`, ":", IFNULL(`hostImage`, "null")) FROM `hosts` ORDER BY `hostID`',
        'tasks' => 'SELECT CONCAT(`taskID`, ":", `taskStateID`) FROM `tasks` ORDER BY `taskID`',
        'assoc' => 'SELECT `igaImageID` FROM `imageGroupAssoc` ORDER BY `igaImageID`',
        'files' => 'SELECT `fdqPathName` FROM `fileDeleteQueue` ORDER BY `fdqID`',
    ] as $key => $sql) {
        $state[$key] = $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }
    return $state;
}

/**
 * The ids of the images that still exist.
 *
 * @param \PDO $pdo the connection
 *
 * @return int[]
 */
function idsImages(\PDO $pdo)
{
    return array_map('intval', $pdo->query('SELECT `imageID` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_COLUMN));
}

/**
 * One image delete, by one path.
 *
 * @param string $path ui-single, ui-mass, rest, rest-mass or model
 * @param array  $ids  the image ids
 *
 * @return array [status, text of the answer]
 */
function idsDelete($path, array $ids)
{
    $status = 200;
    $text = '';
    try {
        if ('rest' === $path) {
            \FOG\Router\Route::delete('image', $ids[0]);
        } elseif ('rest-mass' === $path) {
            \FOG\Router\Route::deletemass('image', ['id' => $ids]);
        } elseif ('model' === $path) {
            (new \FOG\Items\Image($ids[0]))->destroy();
        } else {
            efdRequest('image', '', []);
            $GLOBALS['sub'] = 'delete';
            $GLOBALS['id'] = $ids[0];
            $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
            $_POST = ['remitems' => $ids, 'andFile' => 1];
            $page = new IdsImage();
            if ('ui-single' === $path) {
                $page->delete();
            } else {
                $page->deletemulti();
            }
        }
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $text = json_encode($sent->body);
    } catch (\Exception $e) {
        $status = $e->getCode();
        $text = $e->getMessage();
    }
    return [$status, $text];
}

$two = '2 hosts outside your sites use this image.';
$one = '1 host outside your sites uses this image.';
// The UI turns every refusal that is not a 403 into a 400
// (FOGPagePost::failureCode()); the router and the model keep the 409.
$refusedStatus = ['ui-single' => 400, 'ui-mass' => 400, 'rest' => 409, 'rest-mass' => 409, 'model' => 409];

// --- bounded caller, image 1 used by two hosts in site 20: refused ----------

foreach (['ui-single', 'ui-mass', 'rest', 'rest-mass', 'model'] as $path) {
    idsSeed($pdo);
    idsAs(true);
    $before = idsState($pdo);
    list($status, $text) = idsDelete($path, [1]);
    $after = idsState($pdo);
    $t->check(
        "$path: bounded, image 1 used in site 20: $refusedStatus[$path] with the count, got $status $text",
        $refusedStatus[$path] === (int)$status && false !== strpos($text, $two)
    );
    $t->check(
        "$path: bounded, refused: nothing changed (image, hostImage, task, file queue)",
        $before === $after
    );
}

// --- bounded caller, image 3 used by one host in site 20: the singular ----

idsSeed($pdo);
idsAs(true);
list($status, $text) = idsDelete('rest', [3]);
$t->check(
    "rest: bounded, image 3 used by one host in site 20: 409 with \"$one\", got $status $text",
    409 === (int)$status && false !== strpos($text, $one)
);

// --- bounded caller, image 2 used only in site 10: deleted ----------------

foreach (['ui-single', 'ui-mass', 'rest', 'rest-mass', 'model'] as $path) {
    idsSeed($pdo);
    idsAs(true);
    list($status, $text) = idsDelete($path, [2]);
    $hostImage = $pdo->query('SELECT `hostImage` FROM `hosts` WHERE `hostID` = 4')->fetchColumn();
    $t->check(
        "$path: bounded, image 2 used only in site 10: deleted, got $status $text",
        200 === (int)$status && [1, 3] === idsImages($pdo) && null === $hostImage
    );
}

// --- unbounded caller, image 1 used in site 20: deleted -------------------

foreach (['ui-single', 'ui-mass', 'rest', 'rest-mass', 'model'] as $path) {
    idsSeed($pdo);
    idsAs(false);
    list($status, $text) = idsDelete($path, [1]);
    $left = (int)$pdo->query('SELECT COUNT(*) FROM `hosts` WHERE `hostImage` = 1')->fetchColumn();
    $t->check(
        "$path: '*' holder, image 1 used in site 20: deleted, got $status $text",
        200 === (int)$status && [2, 3] === idsImages($pdo) && 0 === $left
    );
}

// --- mass delete with one refused image: refused whole --------------------

// Several images name them in the plural.
$twoMass = '2 hosts outside your sites use these images.';
foreach (['ui-mass', 'rest-mass'] as $path) {
    idsSeed($pdo);
    idsAs(true);
    $before = idsState($pdo);
    list($status, $text) = idsDelete($path, [2, 1]);
    $t->check(
        "$path: bounded, images 2 (clean) and 1 (site 20): refused with \"$twoMass\", got $status $text",
        $refusedStatus[$path] === (int)$status && false !== strpos($text, $twoMass)
    );
    $t->check(
        "$path: bounded, refused whole: image 2 is not deleted either",
        $before === idsState($pdo)
    );
}

// --- mass delete of images 1 and 3: three distinct hosts, plural ----------

foreach (['ui-mass', 'rest-mass'] as $path) {
    idsSeed($pdo);
    idsAs(true);
    $before = idsState($pdo);
    list($status, $text) = idsDelete($path, [1, 3]);
    $three = '3 hosts outside your sites use these images.';
    $t->check(
        "$path: bounded, images 1 and 3 (site 20): refused with \"$three\", got $status $text",
        $refusedStatus[$path] === (int)$status && false !== strpos($text, $three)
    );
    $t->check(
        "$path: bounded, images 1 and 3 refused: nothing changed",
        $before === idsState($pdo)
    );
}

// --- an active task on an outside host counts, a finished one does not ---

/**
 * Adds image 4, set on host 1 (site 10) only, and task 2 on host 5 (site
 * 20, whose hostImage is 3) for image 4 in the given state.
 *
 * @param \PDO $pdo   the connection
 * @param int  $state the taskStateID of task 2
 *
 * @return void
 */
function idsSeedTask(\PDO $pdo, $state)
{
    idsSeed($pdo);
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, '
        . "`imagePartitionTypeID`, `imageOSID`) VALUES (4, 'ids-task', 'idstask', 1, 1, 1)"
    );
    $pdo->exec(
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
        . 'VALUES (4, 1, 1)'
    );
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 4 WHERE `hostID` = 1');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskImageID`, `taskStateID`, `taskTypeID`) '
        . 'VALUES (2, 5, 4, ' . (int)$state . ', 1)'
    );
}

// Queued (1) and in progress (3): the states the cascade cancels.
foreach ([1, 3] as $state) {
    foreach (['ui-single', 'ui-mass', 'rest', 'rest-mass', 'model'] as $path) {
        idsSeedTask($pdo, $state);
        idsAs(true);
        $before = idsState($pdo);
        list($status, $text) = idsDelete($path, [4]);
        $t->check(
            "$path: bounded, image 4 set on no outside host, active task (state $state) on host 5 in site 20: "
            . "$refusedStatus[$path] with \"$one\", got $status $text",
            $refusedStatus[$path] === (int)$status && false !== strpos($text, $one)
        );
        $t->check(
            "$path: bounded, state $state refused: nothing changed, task 2 not canceled",
            $before === idsState($pdo)
        );
    }
}

// Complete (4) and canceled (5): not active, so not counted.
foreach ([4, 5] as $state) {
    foreach (['ui-single', 'ui-mass', 'rest', 'rest-mass', 'model'] as $path) {
        idsSeedTask($pdo, $state);
        idsAs(true);
        list($status, $text) = idsDelete($path, [4]);
        $taskState = (int)$pdo->query('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 2')->fetchColumn();
        $t->check(
            "$path: bounded, image 4 with a finished task (state $state) on host 5 in site 20: deleted, got $status $text",
            200 === (int)$status && [1, 2, 3] === idsImages($pdo) && $state === $taskState
        );
    }
}

$t->finish();
