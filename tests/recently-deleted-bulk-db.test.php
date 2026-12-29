<?php
/**
 * Several items of Recently Deleted that belong together come back whole, over
 * the real page handlers, the real router and a real scratch database.
 *
 * THE RISK. fog.recyclebin.list.js posts one item at a time, so the order
 * decides what comes back. In the wrong order a host loses its image, a group
 * its hosts, and a submenu is refused.
 *
 * $restore() below posts in the order of the script: the newest deletion first,
 * by ID, and then again what was refused with 400 or 409, as long as the last
 * pass restored something. tests/recently-deleted-bulk-js.test.sh checks that
 * the script does the same.
 *
 *  1. A host and its image, deleted in either order, also in one second.
 *  2. A host whose image stays deleted: it comes back with no image and a note.
 *  3. A group and its hosts, deleted in either order.
 *  4. A menu and its submenu, also when the submenu has the higher ID, and a
 *     submenu whose menu is not ticked.
 *  5. The owner of a WIM file and its edition, in both orders of the IDs.
 *  6. A user who may restore hosts and not images.
 *  7. A menu item with a saved plugin row that cannot come back: the message
 *     says so.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it. The scratch database is per
 * run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN=... php tests/recently-deleted-bulk-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Db\SchemaReconciler;
use FOG\Items\User;
use FOG\Pages\IpxeManagement;
use FOG\Pages\RecycleBinManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    $class = (string)getenv('BIN_PAGE');
    if ('' === $class) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('recently-deleted-bulk');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';
    // A plugin whose notes belong to a menu item and to a note set. A note has
    // lines, and a line has marks.
    $relations = SchemaReconciler::constraints();
    foreach ([
        ['menuNotes', 'mnMenuID', 'pxeMenu', 'pxeID'],
        ['menuNotes', 'mnSetID', 'menuNoteSets', 'msID'],
        ['menuNoteLines', 'mlNoteID', 'menuNotes', 'mnID'],
        ['menuNoteMarks', 'mkLineID', 'menuNoteLines', 'mlID']
    ] as $key) {
        $relations[] = [
            'child' => $key[0], 'column' => $key[1], 'parent' => $key[2], 'pcolumn' => $key[3],
            'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 'menunotes'
        ];
    }
    $memo = FogTestHarness::getStatic(SchemaReconciler::class, '_constraintsMemo');
    FogTestHarness::setStatic(SchemaReconciler::class, '_constraintsMemo', array_fill_keys(array_keys($memo), $relations));
    if ('delete' === $class) {
        Route::deletemass('pxemenuoptions', ['id' => [(int)getenv('BIN_ID')]]);
    } elseif ('ipxe' === $class) {
        (new \ReflectionClass(IpxeManagement::class))->newInstanceWithoutConstructor()->recentlydeletedrestorePost();
    } else {
        (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor()->recyclebinrestorePost();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP recently deleted bulk: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The installed keys of the tables under test, as a server has them. A key
// that the scratch schema cannot take is left out.
$wanted = ['images', 'hosts', 'groups', 'pxeMenu', 'deletedObjects'];
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null) || !in_array($rel['parent'], $wanted, true)) {
        continue;
    }
    try {
        $pdo->exec(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
            $rel['child'],
            $rel['child'],
            $rel['column'],
            $rel['column'],
            $rel['parent'],
            $rel['pcolumn'],
            $rel['action']
        ));
    } catch (\PDOException $e) {
        // Not every declared key fits the scratch schema.
    }
}
$installed = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$missing = array_diff([
    'fk_hosts_hostImage', 'fk_groupMembers_gmHostID', 'fk_groupMembers_gmGroupID', 'fk_pxeMenu_pxeParentID',
    'fk_images_imageWimSourceID'
], $installed);
$t->check('setup: the keys that the order is about are installed, missing: ' . implode(', ', $missing), [] === $missing);

$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'default')");
$pdo->exec("INSERT INTO imageTypes (imageTypeID,imageTypeName,imageTypeValue) VALUES (1,'Single Disk','n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID,imagePartitionTypeName,imagePartitionTypeValue)"
    . " VALUES (1,'Everything','all')");

/** The value of the first column of each row. */
$column = static function ($sql) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
};
/** Deletes one object over REST, and answers the ID of its entry. */
$delete = static function ($type, $id) use ($t, $db, $pdo) {
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "/fog/$type/$id");
    $entry = (int)$pdo->query(
        "SELECT MAX(doID) FROM deletedObjects WHERE BINARY doType='$type' AND doObjectID=$id"
    )->fetchColumn();
    $t->check(
        "setup: $type $id is in Recently Deleted ({$r['status']} " . substr($r['body'], 0, 200) . ')',
        200 === $r['status'] && $entry > 0
    );
    return $entry;
};
/** Posts one entry to the endpoint of its type. Answers [status, body]. */
$post = static function ($entry, $grants = '*') use ($db, $pdo) {
    $type = $pdo->query("SELECT doType FROM deletedObjects WHERE doID=$entry")->fetchColumn();
    $r = wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', "remitems[]=$entry", [
        'BIN_PAGE' => 'pxemenuoptions' === $type ? 'ipxe' : 'recyclebin',
        'BIN_GRANTS' => $grants,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ], false);
    return [$r['status'], (string)$r['body']];
};
/** Restores the entries as the script does. Answers entry => [status, ...]. */
$restore = static function (array $entries, $grants = '*') use ($post) {
    $seen = [];
    rsort($entries);
    do {
        $again = [];
        $worked = false;
        foreach ($entries as $entry) {
            list($status, $body) = $post($entry, $grants);
            $seen[$entry][] = $status;
            $seen['body'][$entry] = $body;
            $worked = $worked || 200 === $status;
            if (in_array($status, [400, 409], true)) {
                $again[] = $entry;
            }
        }
        $entries = $again;
    } while ($worked && $entries);
    return $seen;
};
/** The two IDs change places, so the entries look deleted the other way round. */
$swap = static function ($a, $b) use ($pdo) {
    $pdo->exec("UPDATE deletedObjects SET doID=0 WHERE doID=$a");
    $pdo->exec("UPDATE deletedObjects SET doID=$a WHERE doID=$b");
    $pdo->exec("UPDATE deletedObjects SET doID=$b WHERE doID=0");
};
$show = static function (array $seen, array $entries) {
    return json_encode(array_map(static function ($entry) use ($seen) {
        return $seen[$entry] ?? null;
    }, $entries)) . ' ' . substr(implode(' | ', $seen['body']), 0, 600);
};

// --------------------------------------------------- 1. a host and its image
$n = 100;
foreach ([
    'the image first' => ['image', 'host'],
    'the host first' => ['host', 'image']
] as $what => $order) {
    foreach (['' => false, ', in one second' => true] as $when => $sameSecond) {
        $n++;
        $label = "a host and its image, $what$when";
        $pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID)"
            . " VALUES ($n,'image $n','image$n',1,1,1)");
        $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES ($n,1,1)");
        $pdo->exec("INSERT INTO hosts (hostID,hostName,hostImage) VALUES ($n,'host-$n',$n)");
        $entries = [$delete($order[0], $n), $delete($order[1], $n)];
        $pdo->exec('UPDATE deletedObjects SET doDeletedAt=' . ($sameSecond
            ? "'2026-12-01 10:00:00'"
            : "IF(doID={$entries[1]}, '2026-12-01 10:00:05', '2026-12-01 10:00:00')"));
        $t->check("$label: the first deletion has the lower ID", $entries[0] < $entries[1]);
        $seen = $restore($entries);
        $t->check(
            "$label: both come back, and the host has its image: " . $show($seen, $entries),
            [[200], [200]] === [$seen[$entries[0]], $seen[$entries[1]]]
                && "$n:$n" === $column("SELECT CONCAT(hostID,':',hostImage) FROM hosts INNER JOIN images ON imageID=hostImage WHERE hostID=$n")
        );
    }
}

// ------------------------------------------- 2. the image is not in the ticks
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID) VALUES (201,'left','left',1,1,1)");
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostImage) VALUES (201,'host-201',201)");
$host = $delete('host', 201);
$delete('image', 201);
$seen = $restore([$host]);
$notes = json_decode((string)$seen['body'][$host], true)['skipped'] ?? [];
$t->check(
    'a host whose image stays deleted comes back with no image: ' . $show($seen, [$host]),
    [200] === $seen[$host] && '201:none' === $column("SELECT CONCAT(hostID,':',COALESCE(hostImage,'none')) FROM hosts WHERE hostID=201")
);
$t->check(
    'and a note says so: ' . json_encode($notes),
    1 === count(array_filter($notes, static function ($note) {
        return false !== stripos($note, 'image') && false !== strpos($note, '#201');
    }))
);

// ------------------------------------------------- 3. a group and its hosts
foreach (['the group first' => true, 'the hosts first' => false] as $what => $groupFirst) {
    $n = $groupFirst ? 310 : 320;
    $a = $n + 1;
    $b = $n + 2;
    $pdo->exec("INSERT INTO `groups` (groupID,groupName) VALUES ($n,'group $n')");
    $pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES ($a,'host-$a'),($b,'host-$b')");
    $pdo->exec("INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES ($a,$n),($b,$n)");
    $entries = [];
    foreach ($groupFirst ? [['group', $n], ['host', $a], ['host', $b]] : [['host', $a], ['host', $b], ['group', $n]] as $item) {
        $entries[] = $delete($item[0], $item[1]);
    }
    $seen = $restore($entries);
    $t->check(
        "a group and its hosts, $what: all come back, with the membership: " . $show($seen, $entries),
        "$a,$b" === $column("SELECT gmHostID FROM groupMembers INNER JOIN hosts ON hostID=gmHostID"
            . " INNER JOIN `groups` ON groupID=gmGroupID WHERE gmGroupID=$n ORDER BY gmHostID")
    );
}

// ------------------------------------------------- 4. a menu and its submenu
foreach (['the menu has the higher ID' => false, 'the submenu has the higher ID' => true] as $what => $swapped) {
    $n = $swapped ? 420 : 410;
    $sub = $n + 1;
    $pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeSubmenu) VALUES ($n,'menu $n',1)");
    $pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeParentID) VALUES ($sub,'sub $n',$n)");
    $entries = [$delete('pxemenuoptions', $sub), $delete('pxemenuoptions', $n)];
    if ($swapped) {
        $swap($entries[0], $entries[1]);
        $entries = array_reverse($entries);
    }
    $seen = $restore($entries);
    $t->check(
        "a menu and its submenu, $what: both come back: " . $show($seen, $entries),
        "$sub:$n" === $column("SELECT CONCAT(s.pxeID,':',m.pxeID) FROM pxeMenu s INNER JOIN pxeMenu m ON m.pxeID=s.pxeParentID WHERE s.pxeID=$sub")
            && ($swapped ? [400, 200] : [200]) === $seen[$entries[0]] && [200] === $seen[$entries[1]]
    );
}
$pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeSubmenu) VALUES (430,'menu 430',1)");
$pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeParentID) VALUES (431,'sub 430',430)");
$sub = $delete('pxemenuoptions', 431);
$delete('pxemenuoptions', 430);
$seen = $restore([$sub]);
$t->check(
    'a submenu whose menu is not ticked is refused once, with the reason: ' . $show($seen, [$sub]),
    [400] === $seen[$sub] && false !== strpos($seen['body'][$sub], 'restore its parent menu menu 430 first')
        && '' === $column('SELECT pxeID FROM pxeMenu WHERE pxeID IN (430,431)')
);

// ------------------------------------- 5. the owner of a WIM file, its edition
foreach (['the owner has the higher ID' => false, 'the edition has the higher ID' => true] as $what => $swapped) {
    $n = $swapped ? 520 : 510;
    $edition = $n + 1;
    $pdo->exec('INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID,imageEngine,'
        . "imageGeneration,imageWimIndex,imageWimAppliedBytes,imageWimSourceID) VALUES ($n,'owner $n','owner$n',1,1,1,'wim',4,1,1000,NULL),"
        . "($edition,'edition $n','wim-edition-0000000000000$n',1,1,1,'wim',4,2,2000,$n)");
    $entries = [$delete('image', $edition), $delete('image', $n)];
    if ($swapped) {
        $swap($entries[0], $entries[1]);
        $entries = array_reverse($entries);
    }
    $seen = $restore($entries);
    $t->check(
        "a WIM owner and its edition, $what: both come back: " . $show($seen, $entries),
        "$edition:$n" === $column("SELECT CONCAT(e.imageID,':',o.imageID) FROM images e INNER JOIN images o ON o.imageID=e.imageWimSourceID WHERE e.imageID=$edition")
            && ($swapped ? [409, 200] : [200]) === $seen[$entries[0]] && [200] === $seen[$entries[1]]
    );
}

// ------------------------------------------------ 6. one type is not allowed
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID) VALUES (601,'mixed','mixed',1,1,1)");
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (601,'host-601')");
$entries = [$delete('image', 601), $delete('host', 601)];
$seen = $restore($entries, 'host.view,host.create,image.view');
$t->check(
    'a user who may restore hosts only gets the host, and one refusal for the image: ' . $show($seen, $entries),
    [[403], [200]] === [$seen[$entries[0]], $seen[$entries[1]]]
        && '601' === $column('SELECT hostID FROM hosts WHERE hostID=601')
        && '' === $column('SELECT imageID FROM images WHERE imageID=601')
        && (string)$entries[0] === $column("SELECT doID FROM deletedObjects WHERE doID={$entries[0]}")
);

// ----------------------------- 7. a saved plugin row that cannot come back
$pdo->exec('CREATE TABLE menuNoteSets (msID INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE menuNotes (mnID INT NOT NULL PRIMARY KEY, mnMenuID MEDIUMINT NOT NULL, mnSetID INT NOT NULL,'
    . ' CONSTRAINT fk_menuNotes_mnMenuID FOREIGN KEY (mnMenuID) REFERENCES pxeMenu (pxeID) ON DELETE CASCADE,'
    . ' CONSTRAINT fk_menuNotes_mnSetID FOREIGN KEY (mnSetID) REFERENCES menuNoteSets (msID) ON DELETE CASCADE) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE menuNoteLines (mlID INT NOT NULL PRIMARY KEY, mlNoteID INT NOT NULL,'
    . ' CONSTRAINT fk_menuNoteLines_mlNoteID FOREIGN KEY (mlNoteID) REFERENCES menuNotes (mnID) ON DELETE CASCADE) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE menuNoteMarks (mkID INT NOT NULL PRIMARY KEY, mkLineID INT NOT NULL,'
    . ' CONSTRAINT fk_menuNoteMarks_mkLineID FOREIGN KEY (mkLineID) REFERENCES menuNoteLines (mlID) ON DELETE CASCADE) ENGINE=InnoDB');
$pdo->exec('INSERT INTO menuNoteSets VALUES (1),(2)');
$pdo->exec('UPDATE pxeMenu SET pxeDefault=0');
$pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeDefault) VALUES (440,'menu 440',1),(441,'menu 441',0)");
$pdo->exec('INSERT INTO menuNotes VALUES (1,440,1),(2,440,2),(3,441,1)');
// Note 2 cannot come back: with it go lines 2 and 3, and mark 2.
$pdo->exec('INSERT INTO menuNoteLines VALUES (1,1),(2,2),(3,2)');
$pdo->exec('INSERT INTO menuNoteMarks VALUES (1,1),(2,2)');
$entries = [];
foreach ([440, 441] as $id) {
    wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', '', ['BIN_PAGE' => 'delete', 'BIN_ID' => (string)$id], false);
    $entries[] = (int)$column("SELECT MAX(doID) FROM deletedObjects WHERE doType='pxemenuoptions' AND doObjectID=$id");
}
$t->check(
    'setup: the menu items and their plugin rows are deleted',
    $entries[0] > 0 && $entries[1] > 0 && '' === $column('SELECT mnID FROM menuNotes')
);
$pdo->exec('DELETE FROM menuNoteSets WHERE msID=2');
$pdo->exec("INSERT INTO pxeMenu (pxeID,pxeName,pxeDefault) VALUES (442,'menu 442',1)");
$seen = $restore($entries);
$t->check(
    'a menu item says how many plugin rows did not come back, after the note about the default: ' . $show($seen, $entries),
    'Restored menu 440. It is not the default item, because another item is now the default.'
        . ' Saved plugin rows that were not restored: 4.' === (json_decode($seen['body'][$entries[0]], true)['msg'] ?? null)
);
$t->check(
    'and the rows below a note that came back are there',
    '1' === $column('SELECT mlID FROM menuNoteLines') && '1' === $column('SELECT mkID FROM menuNoteMarks')
);
$t->check(
    'and a menu item whose plugin rows all came back says nothing more: ' . $show($seen, $entries),
    'Restored menu 441.' === (json_decode($seen['body'][$entries[1]], true)['msg'] ?? null)
        && '1,3' === $column('SELECT mnID FROM menuNotes ORDER BY mnID')
);

$t->finish();
