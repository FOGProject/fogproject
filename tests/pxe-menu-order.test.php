<?php
/**
 * The display order of the iPXE boot menu items (#2200).
 *
 * Two halves:
 *
 *  - The rendered menu. IpxeBootMenu is run by the boot-menu renderer with a
 *    Display Order planted on some items, and the order of the `item` lines in
 *    the emitted iPXE script is read back. Order ascending, a tie keeps id
 *    order, an item with no order goes after the numbered ones, and 0 is a
 *    real order that shows first.
 *  - The checks the order page and the add/edit form lean on. They live in
 *    FOG\Util\PxeMenuOrder, a pure class, so they run here on the real code:
 *    one Display Order value, and the id list the order page posts.
 *
 * Each rendered scenario runs in its own process, as in
 * bootmenu-ipxe-output.test.php.
 *
 * Usage: php tests/pxe-menu-order.test.php [path/to/IpxeBootMenu.php]
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = $argv[1] ?? $root . '/packages/web/src/Boot/IpxeBootMenu.php';
require_once $root . '/packages/web/src/Util/PxeMenuOrder.php';

use FOG\Util\PxeMenuOrder;

$t = new FogChecks();

/**
 * Renders one scenario and returns the menu item names in the order the
 * script lists them.
 *
 * @param array $menuOrder [item name => order or null]
 *
 * @return string[]
 */
$itemsFor = function (array $menuOrder) use ($renderer, $classFile) {
    $scenario = [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'menuOrder' => $menuOrder,
    ];
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = (string)shell_exec($cmd);
    preg_match_all('/^item (fog\.[A-Za-z0-9.]+) /m', $out, $m);
    return $m[1];
};

// Stock ids: fog.local 1, fog.memtest 2, fog.reginput 3, fog.reg 5,
// fog.sysinfo 9. A BIOS host that is not registered is shown those five.
$stock = ['fog.local', 'fog.memtest', 'fog.reginput', 'fog.reg', 'fog.sysinfo'];

$t->check(
    'no order anywhere: the menu stays in id order',
    $itemsFor([]) === $stock
);

$t->check(
    'order ascending: numbered items first, by number, then the rest by id',
    $itemsFor(['fog.sysinfo' => 1, 'fog.reg' => 2, 'fog.local' => 3])
        === ['fog.sysinfo', 'fog.reg', 'fog.local', 'fog.memtest', 'fog.reginput']
);

$t->check(
    'equal orders keep id order, and an item with no order is last',
    $itemsFor(['fog.reg' => 5, 'fog.reginput' => 5, 'fog.local' => 5])
        === ['fog.local', 'fog.reginput', 'fog.reg', 'fog.memtest', 'fog.sysinfo']
);

$t->check(
    'a NULL order is after every number, even a large one',
    $itemsFor(['fog.sysinfo' => 2147483647, 'fog.local' => null])
        === ['fog.sysinfo', 'fog.local', 'fog.memtest', 'fog.reginput', 'fog.reg']
);

$t->check(
    'order 0 is an order, not "none": it shows first',
    $itemsFor(['fog.sysinfo' => 0, 'fog.local' => 1])
        === ['fog.sysinfo', 'fog.local', 'fog.memtest', 'fog.reginput', 'fog.reg']
);

// PxeMenuOrder::sort() on rows shaped as Route::getList() returns them.
$row = function ($id, $order) {
    $r = new \stdClass();
    $r->id = $id;
    if (false !== $order) {
        $r->order = $order;
    }
    return $r;
};
$ids = function (array $rows) {
    return array_map(function ($r) {
        return $r->id;
    }, $rows);
};
$t->check(
    'sort: a row with no `order` property sorts as NULL',
    $ids(PxeMenuOrder::sort([$row(1, false), $row(2, 1), $row(3, null)]))
        === [2, 1, 3]
);
$t->check(
    'sort: an order held as a string compares as a number',
    $ids(PxeMenuOrder::sort([$row(1, '10'), $row(2, '9')])) === [2, 1]
);

// One Display Order value: blank is none, a whole number from 0 up is kept.
$bad = function ($raw) {
    try {
        PxeMenuOrder::parseOrder($raw);
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
};
$t->check('parseOrder: blank and null are NULL',
    PxeMenuOrder::parseOrder('') === null
    && PxeMenuOrder::parseOrder('  ') === null
    && PxeMenuOrder::parseOrder(null) === null
    && PxeMenuOrder::parseOrder(false) === null);
$t->check('parseOrder: 0 and a plain number are kept',
    PxeMenuOrder::parseOrder('0') === 0
    && PxeMenuOrder::parseOrder('7') === 7
    && PxeMenuOrder::parseOrder(' 12 ') === 12
    && PxeMenuOrder::parseOrder('2147483647') === 2147483647);
foreach (['-1', '1.5', '1e3', 'abc', '+3', '0x10', '2147483648',
    '99999999999', '١٢'] as $value) {
    $t->check("parseOrder: '$value' is refused", $bad($value));
}
$t->check('parseOrder: an array is refused', $bad(['1']));

// The id list the order page posts.
$badIds = function ($posted, array $existing) {
    try {
        PxeMenuOrder::parseIds($posted, $existing);
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
};
$existing = [4, 1, 3];
$t->check('parseIds: the posted order wins',
    PxeMenuOrder::parseIds(['3', '4', '1'], $existing) === [3, 4, 1]);
$t->check('parseIds: ints are accepted too',
    PxeMenuOrder::parseIds([3, 4, 1], $existing) === [3, 4, 1]);
$t->check('parseIds: an item left out goes last, in the order passed',
    PxeMenuOrder::parseIds(['3'], $existing) === [3, 4, 1]);
$t->check('parseIds: nothing posted is refused',
    $badIds([], $existing) && $badIds(null, $existing)
    && $badIds('1,3,4', $existing));
$t->check('parseIds: an id that is no menu item is refused',
    $badIds(['3', '4', '99'], $existing));
foreach (['abc', '1.5', '-1', '0', '', '1 ', '3;4', '1e1'] as $value) {
    $t->check(
        "parseIds: '$value' is refused",
        $badIds(['3', $value], $existing)
    );
}
$t->check('parseIds: an array inside the list is refused',
    $badIds([['3'], '4'], $existing));
$t->check('parseIds: a repeated id is refused',
    $badIds(['3', '3', '4'], $existing));

$t->finish();
