<?php
/**
 * An imported image or snapin with no storage group gets this server's
 * default group, as its primary.
 *
 * A storage group belongs to one server. A row exported from another server
 * often names a group that does not exist here, so the import leaves the item
 * with no association row. Deploy still works, because getStorageGroup()
 * falls back to the lowest group. Replication, the verification pass and the
 * sync service read the association table, so they skip the item for good.
 * Images were already covered; snapins were not (#2497).
 *
 * This drives the real FOGPage::importDefaultStorageGroup() and the real
 * Image and Snapin classes against the harness's fake database.
 *
 * Gates, each broken once to see it fail:
 *   - an image with no association gets the lowest group, inserted and primary;
 *   - a snapin likewise, in its own table;
 *   - an item that already has a group is left alone;
 *   - another class, and a server with no group, are left alone;
 *   - importText() calls the helper and reports the group it assigned.
 *
 * Usage: php tests/import-default-storage-group.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('import-default-storage-group');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// Storage groups 3, 1 and 2 exist. Group 1, the lowest, is "default".
$groups = [3 => 'Students', 1 => 'default', 2 => 'Staff'];
$writes = [];
$db->responder = function ($sql, $params) use (&$groups, &$writes) {
    if (preg_match('/^\s*(INSERT|UPDATE)/i', $sql)) {
        $writes[] = ['sql' => $sql, 'params' => $params];
    }
    if (preg_match('/FROM `nfsGroups`\s+WHERE `ngID`=:id/', $sql)) {
        $id = (int)($params['id'] ?? $params[':id'] ?? 0);
        // A single-row load: PDODB::get() answers the row itself.
        return isset($groups[$id])
            ? ['ngID' => $id, 'ngName' => $groups[$id], 'ngDesc' => '', 'ngTrustedCIDRs' => '']
            : [];
    }
    if (preg_match('/SELECT `ngID` FROM `nfsGroups`/', $sql)) {
        $rows = [];
        foreach (array_keys($groups) as $id) {
            $rows[] = ['ngID' => $id];
        }
        return $rows;
    }
    return null;
};
// Image::save() asks for the names of the images that are editions, which can
// have no storage group (#3571). None is.
$db->pdo->rowFactory = static function (array $columns, $n) {
    return ['imageName'] === $columns ? null : FogFakePdo::defaultRow($columns, $n);
};

/**
 * Runs the helper on one item, with $existing association rows.
 *
 * @param object $item     the item
 * @param int    $existing what the association COUNT answers
 *
 * @return string
 */
function importGroupRun($item, $existing)
{
    global $db, $writes;
    $writes = [];
    $db->pdo->countValue = $existing;
    return FogTestHarness::callStatic(
        'FOGPage',
        'importDefaultStorageGroup',
        [$item]
    );
}

/**
 * The writes to one table, as [sql, params] pairs.
 *
 * @param string $table the table
 *
 * @return array
 */
function importGroupWritesTo($table)
{
    global $writes;
    return array_values(array_filter($writes, function ($w) use ($table) {
        return false !== strpos($w['sql'], "`$table`");
    }));
}

/**
 * Whether an INSERT into $table bound $group, and an UPDATE set it primary.
 *
 * @param string $table     the association table
 * @param string $groupCol  its group column
 * @param int    $group     the expected group id
 *
 * @return array [inserted, madePrimary]
 */
function importGroupAssigned($table, $groupCol, $group)
{
    $inserted = false;
    $primary = false;
    foreach (importGroupWritesTo($table) as $w) {
        if (0 === stripos(ltrim($w['sql']), 'INSERT')
            && (int)($w['params'][':' . $groupCol . '_insert']
                ?? $w['params']['storagegroupID_0'] ?? 0) === $group
        ) {
            $inserted = true;
        }
        if (0 === stripos(ltrim($w['sql']), 'UPDATE')
            && false !== strpos($w['sql'], 'Primary')
            && (int)($w['params']['storagegroupID'] ?? 0) === $group
        ) {
            $primary = true;
        }
    }
    return [$inserted, $primary];
}

// --- 1. An image with no group --------------------------------------------
$image = (new \FOG\Items\Image())
    ->set('id', 5)
    ->set('name', 'win11')
    ->set('path', 'win11')
    ->set('imageTypeID', 1)
    ->set('imagePartitionTypeID', 1)
    ->set('osID', 9);
$name = importGroupRun($image, 0);
list($ins, $pri) = importGroupAssigned('imageGroupAssoc', 'igaStorageGroupID', 1);
$t->check('an image with no group is associated with the lowest group (1, not 3)', $ins);
$t->check('that group is made the image\'s primary', $pri);
$t->check('the helper names the group it assigned', 'default' === $name);

// --- 2. A snapin with no group --------------------------------------------
$snapin = (new \FOG\Items\Snapin())
    ->set('id', 6)
    ->set('name', 'office')
    ->set('file', 'office.ps1');
$name = importGroupRun($snapin, 0);
list($ins, $pri) = importGroupAssigned('snapinGroupAssoc', 'sgaStorageGroupID', 1);
$t->check('a snapin with no group is associated with the lowest group', $ins);
$t->check('that group is made the snapin\'s primary', $pri);
$t->check('the helper names the snapin\'s group', 'default' === $name);
$t->check(
    'the snapin is not written to the image table',
    [] === importGroupWritesTo('imageGroupAssoc')
);

// --- 3. Items that already have a group -----------------------------------
$t->check('an image that has a group is left alone', '' === importGroupRun($image, 1));
$t->check('  and nothing is written', [] === $writes);
$t->check('a snapin that has a group is left alone', '' === importGroupRun($snapin, 2));
$t->check('  and nothing is written', [] === $writes);

// --- 4. Another class, and a server with no group -------------------------
$host = (new \FOG\Items\Host())->set('id', 7)->set('name', 'pc1');
$t->check('a host is not given a storage group', '' === importGroupRun($host, 0));
$t->check('  and nothing is written', [] === $writes);

$saved = $groups;
$groups = [];
$t->check('with no storage group on the server, nothing is assigned', '' === importGroupRun($image, 0));
$t->check('  and nothing is written', [] === $writes);
$groups = $saved;

// --- 5. importText() calls it and reports the group -----------------------
$method = new \ReflectionMethod(\FOG\Base\FOGPage::class, 'importText');
$lines = file($method->getFileName());
$body = implode('', array_slice(
    $lines,
    $method->getStartLine() - 1,
    $method->getEndLine() - $method->getStartLine() + 1
));
$t->check(
    'importText() calls importDefaultStorageGroup()',
    false !== strpos($body, 'self::importDefaultStorageGroup($Item)')
);
$t->check(
    'importText() reports the assigned group as a row warning',
    1 === preg_match(
        '/importDefaultStorageGroup\(\$Item\);\s*if \(\'\' !== \$defaultGroup\) \{\s*\$rowWarnings\[\] =/',
        $body
    )
);

$t->finish();
