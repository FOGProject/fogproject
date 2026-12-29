<?php
/**
 * Storage Groups -> Overview: the list behind the Images and Snapins counts.
 *
 * StorageGroupManagement::overviewAssignedItems() lists what
 * overviewAssigned() counts, by name, with no LIMIT: the images or snapins
 * assigned to the group, a deleted one not listed, inside the kind's scope
 * fragment. A kind other than image or snapin lists nothing.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-storagegroup-items-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\StorageGroupManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-storagegroup-items');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

// Group 3 holds images 1-3 and snapins 1-2. Group 4 holds image 4.
// Association rows for image 99 and snapin 99 point at a deleted row.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`) VALUES (1, 'b-img'), (2, 'a-img'), (3, 'c-img'), (4, 'other')");
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`) VALUES (1, 'b-snap'), (2, 'a-snap')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 3), (2, 3), (3, 3), (4, 4), (99, 3)');
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`) VALUES (1, 3), (2, 3), (99, 3)');

$images = StorageGroupManagement::overviewAssignedItems(3, 'image');
$t->check('images: by name', ['a-img', 'b-img', 'c-img'] === array_column($images, 'name'));
$t->check('images: rows are id and name only', ['id' => 2, 'name' => 'a-img'] === $images[0]);
$snapins = StorageGroupManagement::overviewAssignedItems(3, 'snapin');
$t->check('snapins: by name', ['a-snap', 'b-snap'] === array_column($snapins, 'name'));
$count = StorageGroupManagement::overviewAssigned(3);
$t->check(
    'the lists are what overviewAssigned() counts, a deleted row in neither',
    count($images) === $count['images'] && count($snapins) === $count['snapins']
);
$t->check(
    'scope: an image outside the fragment is not listed',
    ['a-img', 'c-img'] === array_column(
        StorageGroupManagement::overviewAssignedItems(3, 'image', '`images`.`imageID` <> 1'),
        'name'
    )
);
$t->check(
    'scope: a snapin outside the fragment is not listed',
    ['b-snap'] === array_column(
        StorageGroupManagement::overviewAssignedItems(3, 'snapin', '`snapins`.`sID` <> 2'),
        'name'
    )
);
$scopedCount = StorageGroupManagement::overviewAssigned(3, '`images`.`imageID` <> 1', '`snapins`.`sID` <> 2');
$t->check(
    'scope: the tile counts what the scoped list shows',
    2 === $scopedCount['images'] && 1 === $scopedCount['snapins']
);
$t->check('scope: nothing in scope is an empty list', [] === StorageGroupManagement::overviewAssignedItems(3, 'image', '1=0'));
$t->check('another kind lists nothing', [] === StorageGroupManagement::overviewAssignedItems(3, 'host'));
$t->check('an invalid id is an empty list', [] === StorageGroupManagement::overviewAssignedItems(0, 'image'));
$t->check('an unknown group is an empty list', [] === StorageGroupManagement::overviewAssignedItems(99, 'snapin'));

// The dialog names only the kinds the viewer may list: a user with image.view
// and no snapin.view gets no snapin count button.
$canOf = static function () {
    preg_match('/data-can="([^"]*)"/', StorageGroupManagement::overviewListModal(['image', 'snapin']), $m);
    return $m[1] ?? null;
};
$t->check('a user who holds every permission may list both kinds', 'image snapin' === $canOf());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.view']]);
$t->check('a user with image.view alone may list images only', 'image' === $canOf());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['storagegroup.view']]);
$t->check('a user with neither may list nothing', '' === $canOf());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$ins = [];
$assoc = [];
for ($i = 1; $i <= 201; $i++) {
    $ins[] = sprintf("(%d, 'many%03d')", 100 + $i, $i);
    $assoc[] = sprintf('(%d, 8)', 100 + $i);
}
$pdo->exec('INSERT INTO `images` (`imageID`, `imageName`) VALUES ' . implode(', ', $ins));
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES ' . implode(', ', $assoc));
$t->check('201 images all come back', 201 === count(StorageGroupManagement::overviewAssignedItems(8, 'image')));
$t->finish();
