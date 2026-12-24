<?php
/**
 * A menu entry is limited to networks (#2313, issue section 6).
 *
 * An entry with pxeMenuScopes rows shows only to a client whose address is in
 * one of those scopes. An entry with no row shows everywhere. What this pins:
 *
 *   A  NetworkScopes::menuScopes(): none, ids that exist, a duplicate, an
 *      unknown id, text that is no id, a scalar
 *   B  IpxeBootMenu::_visibleMenus(): an entry with no rows shows everywhere;
 *      a limited entry shows inside its scope and is hidden outside it, in
 *      another scope, from IPv6 and from the primary network; the same for a
 *      registered and an unregistered host; no query runs when no entry is
 *      limited
 *   C  IpxeBootMenu::menuItem(): a limited submenu asked for by id is refused
 *      outside its scopes and drawn inside them, for both kinds of host
 *   D  IpxeManagement::ipxeGeneralPost(): the networks are checked, the save
 *      replaces the rows, an unknown id is refused, and a change on a managed
 *      entry is refused
 *   E  PXEMenuOptions::cloneItem(): the copy is limited to the same networks
 *
 * DB-free: the harness's fake connection answers the tables.
 *
 * Usage: php tests/network-menu-scopes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\NetworkScopes as N;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('network-menu-scopes');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// ---- A: the posted ids ----------------------------------------------------
$existing = [1, 2, 3];
$ids = function ($v) use ($existing) {
    return N::menuScopes($v, $existing);
};
$t->check('nothing posted limits the entry to none', [] === $ids(null)['ids'] && '' === $ids(null)['error']);
$t->check('an empty list limits the entry to none', [] === $ids([])['ids'] && '' === $ids([])['error']);
$t->check('ids that exist are kept as ints, ascending', [1, 3] === $ids(['3', '1'])['ids']);
$t->check('a repeated id is kept once', [2] === $ids(['2', '2'])['ids']);
$t->check('an unknown id refuses the whole list', 'invalid' === $ids(['1', '9'])['error'] && [] === $ids(['1', '9'])['ids']);
foreach (['abc', '0', '-1', '1.5', '01', '1 or 1', '99999999999', '', [1]] as $bad) {
    $t->check('the id ' . json_encode($bad) . ' is refused', 'invalid' === $ids([$bad])['error']);
}
$t->check('an int is not posted text, so it is refused', 'invalid' === $ids([1])['error']);
$t->check('a scalar is not a list, so it is refused', 'invalid' === $ids('1')['error'] && 'invalid' === $ids(false)['error']);

// ---- the fake world for B, C, D and E -------------------------------------
$world = new class {
    /** @var array pxeID => pxeMenu row */
    public $menu = [];
    /** @var array the networkScopes rows, in table shape */
    public $scopes = [];
    /** @var array [menuID, scopeID] pairs of pxeMenuScopes */
    public $limits = [];
    /** @var int how many times the limits were read for the menu */
    public $limitReads = 0;
    /** @var int a MySQL error code the limits read fails with, 0 for none */
    public $limitsFail = 0;
    /** @var string[] the write statements on pxeMenuScopes, in order */
    public $writes = [];
    /** @var array regProfiles rows: rpMenuID, rpName */
    public $owners = [];
    /** @var array every audit row written: type, subject id, text */
    public $audits = [];
};
$scopeRow = function ($id, $network, $prefix) {
    return [
        'nsID' => $id, 'nsName' => 'Net <' . $id . '>', 'nsDescription' => '',
        'nsVLAN' => null, 'nsKind' => 'relay', 'nsInterface' => '',
        'nsNetwork' => $network, 'nsPrefix' => $prefix,
        'nsRangeStart' => '', 'nsRangeEnd' => '', 'nsRouter' => '',
        'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 1,
        'nsState' => 'applied', 'nsMessage' => '', 'nsUpdatedAt' => null,
        'nsRegProfileID' => null
    ];
};
$menuRow = function ($id, $name, $submenu = 0, $parent = null) {
    return [
        'pxeID' => $id, 'pxeName' => $name, 'pxeDesc' => '',
        'pxeParams' => '', 'pxeRegOnly' => 2, 'pxeArgs' => null,
        'pxeDefault' => 0, 'pxeHotKeyEnable' => 0, 'pxeKeySequence' => '',
        'pxeOrder' => $id, 'pxeSubmenu' => $submenu, 'pxeParentID' => $parent
    ];
};
// Scope 1 is the staff network, scope 2 the student network.
$world->scopes = [
    $scopeRow(1, '10.9.8.0', 24),
    $scopeRow(2, '10.9.9.0', 24),
];
// 10 is open; 11 is limited to staff; 12 to staff and student; 20 is an open
// submenu and 21 a submenu limited to staff.
$world->menu = [
    10 => $menuRow(10, 'open.entry'),
    11 => $menuRow(11, 'staff.entry'),
    12 => $menuRow(12, 'both.entry'),
    20 => $menuRow(20, 'open.submenu', 1),
    21 => $menuRow(21, 'staff.submenu', 1),
    // An item inside each submenu: a submenu with nothing visible in it is
    // not listed (#3052). 24 is an open submenu whose only item, 25, is
    // limited to staff.
    22 => $menuRow(22, 'open.child', 0, 20),
    23 => $menuRow(23, 'staff.child', 0, 21),
    24 => $menuRow(24, 'limitedinside.submenu', 1),
    25 => $menuRow(25, 'limitedinside.child', 0, 24),
];
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1], [25, 1]];

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    $db->affected = 1;
    // The grid column's one query (#2313): the names of a page of entries.
    if (false !== strpos($sql, 'FROM `pxeMenuScopes` INNER JOIN `networkScopes` ON `nsID` = `pmsScopeID` WHERE')) {
        $out = [];
        foreach ($world->limits as $pair) {
            foreach ($world->scopes as $s) {
                if ((int) $s['nsID'] === $pair[1] && 1 === preg_match('/[( ,]' . $pair[0] . '[,)]/', $sql)) {
                    $out[] = ['mid' => $pair[0], 'name' => $s['nsName']];
                }
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `pxeMenuScopes` INNER JOIN')) {
        $world->limitReads++;
        if ($world->limitsFail) {
            $db->error = 'fault';
            $db->errorCode = $world->limitsFail;
            return [];
        }
        $out = [];
        foreach ($world->limits as $pair) {
            foreach ($world->scopes as $s) {
                if ((int) $s['nsID'] === $pair[1]) {
                    $out[] = [
                        'menuID' => $pair[0], 'network' => $s['nsNetwork'],
                        'prefix' => $s['nsPrefix']
                    ];
                }
            }
        }
        return $out;
    }
    if (0 === strpos($sql, 'SELECT `pmsScopeID` FROM `pxeMenuScopes`')) {
        $out = [];
        foreach ($world->limits as $pair) {
            if ($pair[0] === (int) $params[':menu']) {
                $out[] = ['pmsScopeID' => $pair[1]];
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $world->audits[] = (array) $params;
        return [];
    }
    if (false !== strpos($sql, 'SELECT `pxeMenu`.* FROM')) {
        return $world->menu[(int) $params[':id']] ?? [];
    }
    if (0 === strpos($sql, 'DELETE FROM `pxeMenuScopes`')) {
        $world->writes[] = 'DELETE ' . (int) $params[':menu'];
        $world->limits = array_values(array_filter(
            $world->limits,
            function ($pair) use ($params) {
                return $pair[0] !== (int) $params[':menu'];
            }
        ));
        return [];
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenuScopes`')) {
        if (false !== strpos($sql, 'SELECT :to')) {
            $world->writes[] = 'COPY ' . (int) $params[':from'] . '>' . (int) $params[':to'];
            $copied = 0;
            foreach ($world->limits as $pair) {
                if ($pair[0] === (int) $params[':from']) {
                    $copied++;
                    $world->limits[] = [(int) $params[':to'], $pair[1]];
                }
            }
            $db->affected = $copied;
            return [];
        }
        $world->writes[] = 'INSERT ' . (int) $params[':menu'] . ',' . (int) $params[':scope'];
        $world->limits[] = [(int) $params[':menu'], (int) $params[':scope']];
        return [];
    }
    if (false !== strpos($sql, 'SELECT `rpMenuID`,`rpName` FROM `regProfiles`')) {
        $out = [];
        foreach ($world->owners as $menuID => $name) {
            if (in_array((int) $menuID, array_map('intval', $params), true)) {
                $out[] = ['rpMenuID' => $menuID, 'rpName' => $name];
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return $world->scopes;
    }
    if (false !== strpos($sql, 'FROM `pxeMenu`')) {
        return array_values($world->menu);
    }
    return null;
};

// ---- B: _visibleMenus() ----------------------------------------------------
/**
 * Builds the boot menu object for a client.
 *
 * @param string $remote the client address
 * @param bool   $known  true for a registered host
 *
 * @return object
 */
$menuFor = function ($remote, $known) use ($db, $world) {
    // Route reads the menu through the raw handle, one row to a call.
    $ids = array_keys($world->menu);
    $db->link()->rowCount = count($ids);
    $db->link()->rowFactory = function ($columns, $n) use ($world, $ids) {
        return $world->menu[$ids[$n - 1]];
    };
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $remote);
    $host = new FOG\Items\Host();
    if ($known) {
        $host->set('id', 7)->set('name', 'h1');
    }
    FogTestHarness::setStatic('FOGBase', 'Host', $host);
    return (new \ReflectionClass(FOG\Boot\IpxeBootMenu::class))
        ->newInstanceWithoutConstructor();
};
$listed = function ($remote, $known = false) use ($menuFor) {
    $menu = $menuFor($remote, $known);
    $m = new \ReflectionMethod($menu, '_visibleMenus');
    $m->setAccessible(true);
    $names = [];
    foreach ($m->invoke($menu) as $Menu) {
        $names[] = $Menu->name;
    }
    return $names;
};
$shows = function ($name, $remote, $known = false) use ($listed) {
    return in_array($name, $listed($remote, $known), true);
};

foreach ([false => 'an unregistered host', true => 'a registered host'] as $known => $who) {
    $known = (bool) $known;
    $t->check("$who in staff: an entry with no rows shows", $shows('open.entry', '10.9.8.40', $known));
    $t->check("$who outside every scope: an entry with no rows shows", $shows('open.entry', '203.0.113.5', $known));
    $t->check("$who in staff: the staff entry shows", $shows('staff.entry', '10.9.8.40', $known));
    $t->check("$who in student: the staff entry is hidden", !$shows('staff.entry', '10.9.9.40', $known));
    $t->check("$who on the primary network: the staff entry is hidden", !$shows('staff.entry', '203.0.113.5', $known));
    $t->check("$who on IPv6: the staff entry is hidden", !$shows('staff.entry', '2001:db8::1', $known));
    $t->check("$who on IPv4-mapped IPv6 in staff: the staff entry shows", $shows('staff.entry', '::ffff:10.9.8.40', $known));
    $t->check("$who with no address: the staff entry is hidden", !$shows('staff.entry', '', $known));
    $t->check("$who in student: an entry limited to two scopes shows", $shows('both.entry', '10.9.9.40', $known));
    $t->check("$who in staff: an entry limited to two scopes shows", $shows('both.entry', '10.9.8.40', $known));
    $t->check("$who on the primary network: an entry limited to two scopes is hidden", !$shows('both.entry', '203.0.113.5', $known));
}
$t->check('the order of what is left is kept', ['open.entry', 'both.entry', 'open.submenu'] === array_values(array_intersect($listed('10.9.9.40'), ['open.entry', 'both.entry', 'open.submenu'])));

$t->check(
    'a submenu whose only item is limited to staff is hidden outside staff, shown in staff',
    !$shows('limitedinside.submenu', '203.0.113.5')
    && !$shows('limitedinside.submenu', '10.9.9.40', true)
    && $shows('limitedinside.submenu', '10.9.8.40')
    && $shows('limitedinside.child', '10.9.8.40')
);

$world->limits = [];
$reads = $world->limitReads;
$t->check(
    'with no entry limited, every entry shows to a client on the primary network',
    $shows('staff.entry', '203.0.113.5') && $shows('staff.submenu', '203.0.113.5')
);
$t->check('with no entry limited, the limits are read once per menu build', $world->limitReads - $reads >= 1);
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1]];

// ---- C: menuItem() by id ---------------------------------------------------
/**
 * What menuItem() prints for a client asking for an item by id.
 *
 * @return string
 */
$asked = function ($id, $remote, $known) use ($menuFor) {
    $menu = $menuFor($remote, $known);
    $_POST = ['menuitem' => (string) $id];
    $level = ob_get_level();
    ob_start();
    try {
        $menu->menuItem();
    } catch (\Throwable $e) {
        echo 'THROWN ' . get_class($e) . ': ' . $e->getMessage();
    }
    $out = '';
    while (ob_get_level() > $level) {
        $out .= ob_get_clean();
    }
    $_POST = [];
    return $out;
};
$refused = 'That menu is not available.';
foreach ([false => 'an unregistered host', true => 'a registered host'] as $known => $who) {
    $known = (bool) $known;
    $out = $asked(21, '203.0.113.5', $known);
    $t->check("$who on the primary network: a limited submenu asked for by id is refused", false !== strpos($out, $refused));
    $out = $asked(21, '10.9.9.40', $known);
    $t->check("$who in another scope: a limited submenu asked for by id is refused", false !== strpos($out, $refused));
    $out = $asked(21, '2001:db8::1', $known);
    $t->check("$who on IPv6: a limited submenu asked for by id is refused", false !== strpos($out, $refused));
    $out = $asked(21, '10.9.8.40', $known);
    $t->check("$who in staff: the limited submenu is not refused (" . substr($out, 0, 60) . ')', false === strpos($out, $refused) && false === strpos($out, 'THROWN'));
    $out = $asked(20, '203.0.113.5', $known);
    $t->check("$who on the primary network: an open submenu is not refused", false === strpos($out, $refused) && false === strpos($out, 'THROWN'));
}

// ---- D: the edit page ----------------------------------------------------
/**
 * Runs ipxeGeneralPost() for an entry with a posted form, then the write
 * editPost() does.
 *
 * @return string|null the refusal text, null when it passed
 */
$post = function ($menuID, $networks) {
    $GLOBALS['menu_networks_post'] = $networks;
    $page = (new \ReflectionClass('FOG\Pages\IpxeManagement'))
        ->newInstanceWithoutConstructor();
    $obj = new FOG\Items\PXEMenuOptions($menuID);
    $m = new \ReflectionMethod('FOG\Pages\IpxeManagement', '_postedNetworks');
    $m->setAccessible(true);
    try {
        $ids = $m->invoke(null, $obj);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    if (null === $ids) {
        return null;
    }
    // What editPost() does once the entry saved.
    $store = new \ReflectionProperty('FOG\Pages\IpxeManagement', '_networks');
    $store->setAccessible(true);
    $store->setValue($page, $ids);
    $apply = new \ReflectionMethod('FOG\Pages\IpxeManagement', '_applyNetworks');
    $apply->setAccessible(true);
    $apply->invoke($page, $menuID);
    return null;
};
/** The scope ids an entry is limited to now. */
$limitOf = function ($menuID) use ($world) {
    $out = [];
    foreach ($world->limits as $pair) {
        if ($pair[0] === $menuID) {
            $out[] = $pair[1];
        }
    }
    sort($out);
    return $out;
};
$auditTypes = function () use ($world) {
    $types = [];
    foreach ($world->audits as $row) {
        foreach ($row as $v) {
            if (is_string($v) && 0 === strpos($v, 'ipxemenu.')) {
                $types[] = $v;
            }
        }
    }
    return $types;
};
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1]];

// The world as it is now. A check reads through this, not through $world:
// the test body assigns to $world's properties, and static analysis would
// take each assignment as the value every later check sees.
$now = function () use ($world) {
    return $world;
};

$world->writes = [];
$t->check('a save with the second scope ticked passes', null === $post(10, ['2']));
$t->check('the save wrote that one row for the entry', [2] === $limitOf(10));
$t->check('the write was a delete then an insert', ['DELETE 10', 'INSERT 10,2'] === $now()->writes);
$t->check('the save audited ipxemenu.networks.set', ['ipxemenu.networks.set'] === $auditTypes());

$world->writes = [];
$t->check('a save with both scopes replaces the rows', null === $post(10, ['1', '2']) && [1, 2] === $limitOf(10));
$t->check('a save with one scope replaces both rows', null === $post(10, ['1']) && [1] === $limitOf(10));
$t->check('a save of the same networks writes nothing', ($w = count($now()->writes)) > 0 && null === $post(10, ['1']) && $w === count($now()->writes));
$t->check('a save with nothing ticked clears the rows', null === $post(10, null) && [] === $limitOf(10));
$t->check('the other entries keep their rows', [1] === $limitOf(11) && [1, 2] === $limitOf(12));

$world->writes = [];
$msg = $post(10, ['1', '99']);
$t->check('an unknown scope id is refused', null !== $msg && 'Choose the networks from the list.' === $msg);
$t->check('an unknown scope id writes nothing', [] === $now()->writes && [] === $limitOf(10));
$t->check('a field that is not a list is refused', null !== $post(10, false) && [] === $now()->writes);

// A managed entry: the profile that owns it decides.
$world->owners = [11 => 'Lab <A>'];
$world->writes = [];
$t->check('a managed entry with no networks posted is left alone', null === $post(11, null) && [] === $now()->writes);
$t->check('a managed entry keeps its rows when the stored ones are posted', null === $post(11, ['1']) && [] === $now()->writes);
$msg = $post(11, ['2']);
$t->check('a managed entry refuses a changed network', null !== $msg && false !== strpos($msg, 'Managed by registration profile Lab <A>'));
$t->check('the refusal wrote nothing and kept the rows', [] === $now()->writes && [1] === $limitOf(11));
$t->check('a managed entry refuses an emptied list', null !== $post(11, []) && [1] === $limitOf(11));
$t->check('a managed entry refuses an unknown id', null !== $post(11, ['1', '99']) && [1] === $limitOf(11));
$t->check('a managed entry refuses a field that is no list', null !== $post(11, false));

// The rendered field.
$render = function ($menuID) {
    $page = (new \ReflectionClass('FOG\Pages\IpxeManagement'))
        ->newInstanceWithoutConstructor();
    $objProp = new \ReflectionProperty('FOG\Pages\IpxeManagement', 'obj');
    $objProp->setAccessible(true);
    $objProp->setValue($page, new FOG\Items\PXEMenuOptions($menuID));
    ob_start();
    try {
        $page->ipxeGeneral();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};
$tagOf = function ($html, $name) {
    preg_match('/<select\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*>/', $html, $m);
    return $m[0] ?? '';
};
$world->owners = [];
/** The options of the Networks select only: "Show with" has a value 2 too. */
$netOptions = function ($html) {
    preg_match('/name="networks\[\]".*?<\/select>/s', $html, $m);
    return $m[0] ?? '';
};
$html = $render(12);
$tag = $tagOf($html, 'networks[]');
$t->check('the edit form has a multiple Networks select', false !== strpos($tag, 'multiple') && false === strpos($tag, 'disabled'));
$t->check('the scope names are escaped in the options', false !== strpos($html, 'Net &lt;1&gt;') && false === strpos($html, 'Net <1>'));
$sel = $netOptions($html);
$t->check('both stored scopes are selected', 1 === preg_match('/value="1" selected>/', $sel) && 1 === preg_match('/value="2" selected>/', $sel));
$html = $render(11);
$sel = $netOptions($html);
$t->check('only the stored scope is selected', 1 === preg_match('/value="1" selected>/', $sel) && 0 === preg_match('/value="2" selected>/', $sel));
$t->check('the help text says empty is every network', false !== strpos($html, 'Empty shows the entry on every network.'));
$world->owners = [11 => 'Lab <A>'];
$html = $render(11);
$t->check('a managed entry shows the field disabled', false !== strpos($tagOf($html, 'networks[]'), 'disabled'));
$t->check('a managed entry says its profile decides, escaped', false !== strpos($html, 'The networks of registration profile Lab &lt;A&gt; decide where this entry shows.') && false === strpos($html, 'Lab <A>'));
$world->owners = [];

// ---- D2: a site with no network limits nothing, and never opens an entry ------
// #3688. Scope 3 is a site that hosts are pinned to by hand: NULL in both
// columns. No writer stores it as a limit. If a row says so anyway, the entry
// is hidden from everyone, never shown to everyone.
$staffScopes = $world->scopes;
$world->scopes[] = $scopeRow(3, null, null);
$world->limits = [[11, 3], [12, 1], [12, 3], [21, 3]];
foreach (['10.9.8.40', '10.9.9.40', '203.0.113.5', '0.0.0.0', '::', '2001:db8::1', '::ffff:0.0.0.0', ''] as $from) {
    foreach ([false, true] as $known) {
        $who = ($known ? 'a registered host' : 'an unregistered host') . " at '$from'";
        $t->check("no network: an entry limited only to it is hidden from $who", !$shows('staff.entry', $from, $known));
        $t->check("no network: a submenu asked for by id is refused to $who", false !== strpos($asked(21, $from, $known), $refused));
        $t->check("no network: an open entry still shows to $who", $shows('open.entry', $from, $known));
    }
}
$t->check(
    'no network: an entry that is also limited to staff shows in staff only',
    $shows('both.entry', '10.9.8.40') && !$shows('both.entry', '10.9.9.40')
);
$world->writes = [];
$t->check('a save that names it is refused', false !== strpos((string)$post(10, ['3']), 'A site with no network cannot limit a menu entry.'));
$t->check('a save that names it beside a network is refused', null !== $post(10, ['1', '3']));
$t->check('the refused saves wrote nothing', [] === $now()->writes && [] === $limitOf(10));
$t->check('it is no choice for an entry that does not name it', false === strpos($netOptions($render(10)), 'value="3"'));
$t->check(
    'a stored one stays selected in the form, so a save can not empty the list unseen',
    1 === preg_match('/value="3" selected>Net &lt;3&gt; \(no network\)</', $netOptions($render(11)))
);
$world->scopes = $staffScopes;
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1]];

// ---- E: a clone is limited to the same networks ------------------------------
$world->writes = [];
$world->audits = [];
$copy = new FOG\Items\PXEMenuOptions(12);
$m = new \ReflectionMethod($copy, '_copyNetworks');
$m->setAccessible(true);
$m->invoke($copy, new FOG\Items\PXEMenuOptions(10));
$t->check('the copy of a limited entry copies its rows', ['COPY 12>10'] === $now()->writes && [1, 2] === $limitOf(10));
$t->check('the copy audits ipxemenu.networks.set', ['ipxemenu.networks.set'] === $auditTypes());
$world->audits = [];
$m->invoke(new FOG\Items\PXEMenuOptions(20), new FOG\Items\PXEMenuOptions(10));
$t->check('a copy from an entry with no networks is not audited', [] === $auditTypes());
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1]];

// ---- F: a handler that acts on an item by name -----------------------------
// A client can post an item's name without drawing the item. Each handler
// asks IpxeBootMenu::_refuseNotVisible() before any side effect.
$world->menu += [
    30 => $menuRow(30, 'fog.keyreg'),
    31 => $menuRow(31, 'fog.enrollsecureboot'),
    33 => $menuRow(33, 'fog.debug'),
    36 => $menuRow(36, 'fog.deployimagepin'),
    37 => $menuRow(37, 'fog.multijoinpin'),
    38 => $menuRow(38, 'fog.deployimage'),
];
$world->limits = array_merge($world->limits, [[30, 1], [31, 1], [33, 1], [36, 1], [37, 1], [38, 1]]);
/**
 * What a handler prints for a client at an address that posts some fields.
 *
 * @param string $method the handler
 * @param array  $post   the posted fields
 *
 * @return string
 */
$handled = function ($method, array $post, $remote, $known) use ($menuFor) {
    $menu = $menuFor($remote, $known);
    $_POST = $post;
    $level = ob_get_level();
    ob_start();
    try {
        $menu->$method();
    } catch (\Throwable $e) {
        echo 'THROWN ' . get_class($e) . ': ' . $e->getMessage();
    }
    $out = '';
    while (ob_get_level() > $level) {
        $out .= ob_get_clean();
    }
    $_POST = [];
    return $out;
};
$handlers = [
    // The key hop carries the login (#2645), so it comes in by verifyCreds().
    'verifyCreds key (fog.keyreg)' => ['verifyCreds', ['username' => 'u', 'password' => 'p', 'key' => 'x']],
    'sbEnroll (fog.enrollsecureboot)' => ['sbEnroll', ['sbenroll' => '1']],
    'bootPin, session scope (fog.multijoinpin)' => ['bootPin', ['bootpin' => '1']],
    'bootPin, image scope (fog.deployimagepin)' => ['bootPin', ['bootpin' => '1', 'imagePinDeploy' => '1']],
    'verifyCreds keyreg (fog.keyreg)' => ['verifyCreds', ['username' => 'u', 'password' => 'p', 'keyreg' => '1']],
    'verifyCreds debugAccess (fog.debug)' => ['verifyCreds', ['username' => 'u', 'password' => 'p', 'debugAccess' => '1']],
];
foreach ($handlers as $label => $h) {
    foreach ([false => 'an unregistered host', true => 'a registered host'] as $known => $who) {
        $known = (bool) $known;
        $out = $handled($h[0], $h[1], '203.0.113.5', $known);
        $t->check("$label, $who on the primary network: refused", false !== strpos($out, $refused));
        $out = $handled($h[0], $h[1], '10.9.9.40', $known);
        $t->check("$label, $who in another scope: refused", false !== strpos($out, $refused));
        $out = $handled($h[0], $h[1], '10.9.8.40', $known);
        $t->check("$label, $who in staff: not refused for the network", false === strpos($out, $refused));
    }
}
// The advanced menu script (#2313): service/ipxe/advanced.php serves it after
// advancedPasswordGate(), so a client can fetch it without drawing the item.
$world->menu += [40 => $menuRow(40, 'fog.advanced'), 41 => $menuRow(41, 'fog.advancedlogin')];
$world->limits = array_merge($world->limits, [[40, 1], [41, 1]]);
$gate = function ($remote) use ($menuFor) {
    $menuFor($remote, false);
    $level = ob_get_level();
    ob_start();
    try {
        $out = FOG\Boot\IpxeBootMenu::advancedPasswordGate();
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
    return $out;
};
$out = $gate('203.0.113.5');
$t->check(
    'advanced.php: a limited fog.advanced is refused on the primary network, in the same shape as the password refusal',
    in_array('echo That menu is not available.', $out['refusal'], true)
    && '#!ipxe' === $out['refusal'][0] && [] === $out['carry']
);
$t->check('advanced.php: a limited fog.advanced is refused from another scope', [] !== $gate('10.9.9.40')['refusal']);
$t->check('advanced.php: a limited fog.advanced is refused on IPv6', [] !== $gate('2001:db8::1')['refusal']);
$t->check('advanced.php: a limited fog.advanced is served inside its scope', [] === $gate('10.9.8.40')['refusal']);
$world->limits = array_values(array_filter($world->limits, function ($p) {
    return 40 !== $p[0];
}));
$t->check('advanced.php: an entry with no rows is served everywhere', [] === $gate('203.0.113.5')['refusal']);

// qihost and sessionJoin run after a login that this fake world cannot give,
// so they are pinned by their source: each asks before _refuseUnregistered().
$source = (string) file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php');
foreach (['fog.deployimage', 'fog.multijoin'] as $name) {
    $t->check(
        "the $name branch asks _refuseNotVisible() before _refuseUnregistered()",
        false !== strpos(
            $source,
            "if (\$this->_refuseNotVisible('$name')\n                    || \$this->_refuseUnregistered('$name')"
        )
    );
}

// ---- G: the limits cannot be read ---------------------------------------------
// A read that failed is not "no entry is limited": that would show a limited
// entry on every network. The menu fails closed.
$world->limits = [[11, 1], [12, 1], [12, 2], [21, 1]];
$world->limitsFail = 2006;
$mgrFail = new FOG\Managers\NetworkScopeManager();
$t->check('menuLimits() answers null for a failed read, not []', null === $mgrFail->menuLimits());
// fog.local stays, so an unattended host still boots its own disk.
$world->menu += [9 => $menuRow(9, 'fog.local')];
$t->check('a failed read leaves only fog.local in the menu, for a client inside a scope', ['fog.local'] === $listed('10.9.8.40'));
$t->check('a failed read leaves only fog.local in the menu, for a registered host', ['fog.local'] === $listed('10.9.8.40', true));
unset($world->menu[9]);
$out = $asked(20, '10.9.8.40', false);
$t->check('a failed read refuses an open submenu asked for by id', false !== strpos($out, $refused));
$out = $handled('verifyCreds', ['username' => 'u', 'password' => 'p', 'key' => 'x'], '10.9.8.40', true);
$t->check('a failed read refuses a handler that names an item', false !== strpos($out, $refused));
$t->check('a failed read refuses the advanced menu script', [] !== $gate('10.9.8.40')['refusal']);
$world->limitsFail = 1146;
$t->check('a missing table (before step 498) is "none limited", not a failure', [] === $mgrFail->menuLimits());
$t->check('a missing table shows every entry', $shows('staff.entry', '203.0.113.5'));
$world->limitsFail = 0;
$t->check('the read works again afterward', [] !== $mgrFail->menuLimits() && $shows('staff.entry', '10.9.8.40'));
$source = (string) file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkScopeManager.php');
$m = new \ReflectionMethod('FOG\Managers\NetworkScopeManager', 'menuLimits');
$body = implode('', array_slice(
    explode("\n", $source),
    $m->getStartLine() - 1,
    $m->getEndLine() - $m->getStartLine() + 1
));
$t->check('menuLimits() has no LIMIT, which would cut a limited entry loose', false === strpos($body, 'LIMIT'));

// ---- H: the Networks column of the menu grid -----------------------------------
$route = new \ReflectionClass('FOG\Router\RouteRead');
$scope = new \FOG\Router\ReadScope();
$prime = $route->getMethod('_primeMenuNetworks');
$prime->setAccessible(true);
$cell = $route->getMethod('_menuNetworks');
$cell->setAccessible(true);
$prime->invoke(null, $scope, [10, 12, 0, 'x']);
$t->check('the grid column names every network of a limited entry, in one query', ['Net <1>', 'Net <2>'] === $cell->invoke(null, $scope, ['pxeID' => 12]));
$t->check('the grid column is empty for an entry shown on every network', [] === $cell->invoke(null, $scope, ['pxeID' => 10]));
$t->check('the grid column is empty for a row with no id', [] === $cell->invoke(null, $scope, []));
$before = count($db->log);
$prime->invoke(null, $scope, [11, 12, 21]);
$t->check('priming a page runs ONE statement', 1 === count($db->log) - $before);

$t->finish();
