<?php
/**
 * Image::save() refuses an image path that overlaps a sync item (#2336).
 *
 * The image replicator removes what is not in the image on a target, and an
 * image delete "and file" removes the folder. So an image at the folder of a
 * sync item, above it or below it, would remove the files of that item. The
 * reverse check runs for a new path or a changed one, through the real
 * save() and the real Route lookups, on a database that holds a few rows.
 *
 * Usage: php tests/image-syncpath-overlap.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-syncpath-overlap');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$columnsOf = function ($class) {
    $ref = new \ReflectionProperty($class, 'databaseFields');
    $ref->setAccessible(true);
    $obj = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    return $ref->getValue($obj);
};
$spRow = function ($id, $name, $path) {
    return [
        'spID' => $id,
        'spName' => $name,
        'spPath' => $path,
        'spIsEnabled' => 1,
        'spToReplicate' => 1,
        'spDeleteOnTarget' => 0,
        'spCreatedTime' => '2026-12-02 00:00:00',
        'spCreatedBy' => '',
    ];
};
$syncRows = [
    7 => $spRow(7, 'Post-download scripts', 'postdownloadscripts'),
    9 => $spRow(9, 'Drivers', 'drivers'),
];
// Image 5 is stored at `legacy`; the test moves sync item 9 there below,
// to stand for a row that a database edit put in place.
// The load joins the related tables, so the row carries their columns too.
$imageRow = ['imageID' => 5, 'imageName' => 'Legacy', 'imagePath' => 'legacy',
    'imageTypeID' => 1, 'imageOSID' => 9];
foreach (['Image', 'OS', 'ImagePartitionType', 'ImageType', 'Architecture'] as $class) {
    $imageRow += array_fill_keys(
        array_values($columnsOf('FOG\Items\\' . $class)),
        ''
    );
}
$db->responder = function ($sql, $params) use (&$syncRows, $imageRow) {
    if (preg_match('/FROM `syncPaths`\s+WHERE `spID`/', $sql)) {
        return $syncRows[(int)($params[':id'] ?? 0)] ?? [];
    }
    if (preg_match('/^SELECT `spID` FROM `syncPaths`/', $sql)) {
        return array_map(function ($row) {
            return ['spID' => $row['spID']];
        }, array_values($syncRows));
    }
    if (preg_match('/FROM `images`.*WHERE `imageID`/s', $sql)) {
        return $imageRow;
    }
    return null;
};

/**
 * The refusal message, 'wrote' when the image row was written, or ''.
 */
$save = function (callable $build) use ($db) {
    $db->log = [];
    try {
        $build()->save();
        $message = '';
    } catch (\InvalidArgumentException $e) {
        $message = $e->getMessage();
    }
    $wrote = (bool)preg_grep('/^\s*(INSERT|UPDATE|REPLACE)\b.*`images`/is', $db->log);
    return $wrote ? 'wrote' : $message;
};
$newImage = function ($path) {
    return function () use ($path) {
        return (new FOG\Items\Image())
            ->set('name', 'New image')
            ->set('path', $path)
            ->set('imageTypeID', 1)
            ->set('osID', 9);
    };
};

$refused = [
    'drivers' => 'the sync item Drivers',
    'Drivers' => 'the sync item Drivers',
    'drivers/win10' => 'the sync item Drivers',
];
foreach ($refused as $path => $fragment) {
    $why = $save($newImage($path));
    $t->check(
        "Image::save() refuses a new image at $path: $fragment",
        0 === strpos($why, 'The path ' . $path . ' overlaps ')
        && false !== strpos($why, $fragment)
    );
}
// The folders of the built-in sync items are folders of FOG. That check is
// first and has its own message (#3695).
foreach (['postdownloadscripts', 'dev', 'dev/postinitscripts'] as $path) {
    $t->check(
        "Image::save() refuses a new image at $path: a folder of FOG",
        'Please choose a different filename/path as this is reserved' === $save($newImage($path))
    );
}
// A `.` or `..` folder is refused with its own message, before the overlap
// compare: one that overlaps a sync item (./drivers, x/../drivers), one
// above ftppath (../x), and ones that overlap nothing.
foreach (['./drivers', 'x/../drivers', '../x', 'x/./win', 'a/../b', 'win/.'] as $path) {
    $t->check(
        "Image::save() refuses a new image at $path: a . or .. folder",
        false !== strpos(
            $save($newImage($path)),
            'has a . or .. folder'
        )
    );
}
// A control character in the name or the path would split the lftp script.
$t->check(
    'Image::save() refuses a new image with a newline in the name',
    'The image name x\\n!echo INJECTED # has a control character.' === $save(function () {
        return (new FOG\Items\Image())
            ->set('name', "x\n!echo INJECTED #")
            ->set('path', 'win10')
            ->set('imageTypeID', 1)
            ->set('osID', 9);
    })
);
$t->check(
    'Image::save() refuses a new image with a newline in the path',
    'The image path win\\n10 has a control character.' === $save($newImage("win\n10"))
);
$t->check(
    'Image::save() refuses a changed stored image name with a newline',
    'The image name a\\rb has a control character.' === $save(function () {
        return (new FOG\Items\Image(5))->set('name', "a\rb");
    })
);
$t->check(
    'Image::save() writes a new image at a free path',
    'wrote' === $save($newImage('win10'))
);
$t->check(
    'a path that only starts like a sync item is free',
    'wrote' === $save($newImage('drivers2'))
);

// A stored image whose path a sync item now overlaps (a database edit):
// an unrelated save still works, and a move onto a sync item is refused.
$syncRows[9] = $spRow(9, 'Drivers', 'legacy');
$t->check(
    'an unrelated save of a stored image does not check its unchanged path',
    'wrote' === $save(function () {
        return (new FOG\Items\Image(5))->set('name', 'Renamed');
    })
);
$syncRows[9] = $spRow(9, 'Drivers', 'drivers');
$t->check(
    'moving a stored image onto a sync item is refused',
    false !== strpos(
        $save(function () {
            return (new FOG\Items\Image(5))->set('path', 'drivers/x');
        }),
        'the sync item Drivers'
    )
);

$t->finish();
