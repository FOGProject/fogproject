<?php
/**
 * iPXE menu export (#2272).
 *
 * The iPXE page gets an Export entry, exports a submenu parent by name, and
 * carries a trailing haspassword flag that never exposes the password hash.
 * This drives the REAL FOGPage::_buildExportColumns(),
 * FOGPage::_buildSubMenuItems() and FOGManagerController::dataOutput() by
 * reflection, with PxeMenuPassword::protectedIds() reading a fake database.
 *
 * Usage: php tests/ipxe-export.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ipxe-export');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// The pxeMenuPasswords read. $protected is the answer; null models a failed
// read. $reads counts how many times the table was queried. Both live on one
// object so the closure and the checks below share them.
$state = new class {
    /** @var int[]|null */
    public $protected = [5, 9];
    /** @var int */
    public $reads = 0;

    /**
     * Method call, so the checks read the count the closure left behind.
     *
     * @return int
     */
    public function reads()
    {
        return $this->reads;
    }
};
$db->responder = function ($sql) use ($state, $db) {
    if (false === strpos($sql, 'pxeMenuPasswords')) {
        return null;
    }
    $state->reads++;
    $protected = $state->protected;
    if (null === $protected) {
        $db->error = 'server has gone away';
        $db->errorCode = 2006;
        return [];
    }
    $db->error = false;
    $db->errorCode = false;
    $rows = [];
    foreach ($protected as $id) {
        $rows[] = ['pmpMenuID' => $id];
    }
    return $rows;
};

// The submenu: export sits between add and order. The builder drops links
// the acting user may not follow, so act as an administrator.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$subMenu = new \ReflectionMethod('FOG\\Base\\FOGPage', '_buildSubMenuItems');
$subMenu->setAccessible(true);
$keys = array_keys($subMenu->invoke(null, 'ipxe'));
$posExport = array_search('export', $keys, true);
$t->check(
    'ipxe submenu has export between add and order (' . implode(',', $keys) . ')',
    false !== $posExport
    && array_search('add', $keys, true) < $posExport
    && $posExport < array_search('order', $keys, true)
);
$t->check(
    'ipxe submenu has import right after export (' . implode(',', $keys) . ')',
    false !== $posExport
    && ($keys[$posExport + 1] ?? '') === 'import'
);

// ipxe.view alone is enough to see the export link.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['ipxe.view']]);
$viewKeys = array_keys($subMenu->invoke(null, 'ipxe'));
$t->check(
    'ipxe.view shows export (' . implode(',', $viewKeys) . ')',
    in_array('export', $viewKeys, true)
);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// Foreign keys.
// The generic import reads getFkConfig(). Until the iPXE import lands it
// must not resolve a parent by name: an unresolved name would only warn and
// put the item on the top menu, where today the row is refused.
$t->check(
    'getFkConfig(PXEMenuOptions) is empty, so the generic import still refuses a parent by name',
    [] === \FOG\Base\FOGPage::getFkConfig('PXEMenuOptions')
);
$t->check(
    'fkIdToName for parent 0 (top level) is empty',
    '' === FogTestHarness::callStatic(
        'FOGPage',
        'fkIdToName',
        ['PXEMenuOptions', 'name', 0]
    )
);

// The real column list.
$page = (new \ReflectionClass('FOG\\Pages\\IpxeManagement'))
    ->newInstanceWithoutConstructor();
$childClass = new \ReflectionProperty('FOG\\Base\\FOGPage', 'childClass');
$childClass->setAccessible(true);
$childClass->setValue($page, 'PXEMenuOptions');
$build = new \ReflectionMethod('FOG\\Base\\FOGPage', '_buildExportColumns');
$build->setAccessible(true);
list(, $tableID, $columns) = $build->invoke($page);
$dt = array_map(function ($c) {
    return $c['dt'];
}, $columns);

$t->check(
    'columns end with haspassword (' . implode(',', $dt) . ')',
    'haspassword' === end($dt) && 1 === count(array_keys($dt, 'haspassword'))
);
$parentCol = array_values(array_filter($columns, function ($c) {
    return 'parent' === $c['dt'];
}));
$t->check(
    'the export writes parent through a name formatter',
    1 === count($parentCol) && isset($parentCol[0]['formatter'])
        && is_callable($parentCol[0]['formatter'])
);
$t->check(
    'columns carry the menu fields and the parent',
    [] === array_diff(
        ['name', 'description', 'params', 'default', 'regMenu', 'args',
            'hotkey', 'keysequence', 'order', 'parent', 'submenu'],
        $dt
    )
);
$leak = [];
foreach ($columns as $c) {
    if (preg_match('/hash|pmp|password/i', $c['dt'] . ' ' . $c['db'])
        && 'haspassword' !== $c['dt']
    ) {
        $leak[] = $c['dt'];
    }
}
$t->check(
    'no hash or pxeMenuPasswords column is exported (' . implode(',', $leak) . ')',
    [] === $leak
);
$t->check(
    'the id column stays in the query for haspassword',
    'pxeID' === $tableID
    && 'pxeID' === $columns[count($columns) - 1]['db']
);

// Values. Rows are keyed by the db column, as the query returns them.
$rows = [];
for ($i = 1; $i <= 12; $i++) {
    $rows[] = ['pxeID' => (string)$i, 'pxeName' => 'item' . $i,
        'pxeParentID' => '0'];
}
$flags = function (array $rows) use ($columns) {
    $out = [];
    foreach (\FOG\Base\FOGManagerController::dataOutput($columns, $rows) as $r) {
        $out[] = $r['haspassword'];
    }
    return $out;
};

$state->protected = [5, 9];
$state->reads = 0;
$got = $flags($rows);
$want = [];
for ($i = 1; $i <= 12; $i++) {
    $want[] = in_array($i, [5, 9], true) ? '1' : '0';
}
$t->check(
    'haspassword is 1 for a protected id and 0 otherwise (' . implode('', $got) . ')',
    $want === $got
);
$t->check(
    'protectedIds is read once for 12 rows (read ' . $state->reads() . ')',
    1 === $state->reads()
);

$state->protected = [];
$t->check(
    'no protected items: every row is 0',
    array_fill(0, 12, '0') === $flags($rows)
);

$state->protected = null;
$t->check(
    'a failed read writes 1 for every row, not 0',
    array_fill(0, 12, '1') === $flags($rows)
);

$t->finish();
