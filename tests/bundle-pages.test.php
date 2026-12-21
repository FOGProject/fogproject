<?php
/**
 * The Bundles page, its two tab twins and its menu entry (#2707).
 *
 * Rules pinned:
 *
 *   - The Bundles page edit view has the General, Software, Snapins,
 *     Printers and Granted to tabs, and its post handler reaches each;
 *   - the Granted to tab lists only the groups and hosts in the user's
 *     scope, says "%d more outside your sites" for the rest, and shows every
 *     row with no count for a user with no boundary;
 *   - a bundle with a grantor outside the user's sites shows a callout on the
 *     Software, Snapins and Printers tabs and renders "Add selected" (and
 *     Link software) disabled, with no Create button; Remove stays enabled.
 *     A bundle with none shows no callout and an enabled control;
 *   - the group and host edit pages carry a Bundles tab, and each renders;
 *   - every NEW item a Bundles tab posts reaches Bundle::addItems(), and a
 *     group's reaches Group::addBundles();
 *   - the sidebar lists Bundles right after Software only for a user who
 *     holds bundle.view.
 *
 * Only the database is faked. The page methods run for real.
 *
 * Usage: php tests/bundle-pages.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Pages\BundleManagement;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('bundle-pages');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

$GLOBALS['node'] = 'bundle';
$GLOBALS['sub'] = 'edit';

// A signed-in user who may edit bundles: the software grid only draws its
// write controls (Link, Save) for bundle.edit.
$user = (new User())->set('id', 3)->set('name', 'menu');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [3 => ['bundle.view', 'bundle.edit']]
);

/**
 * A bundle stand-in: an id, and the answer to the scope question.
 */
class BundlePagesStubBundle
{
    /** @var bool */
    public $outside = false;
    public function get($key)
    {
        return 'id' === $key ? 5 : '';
    }
    public function hasGrantorsOutsideScope()
    {
        return $this->outside;
    }
    public function assertItemsChangeable()
    {
        if ($this->outside) {
            throw new \Exception('outside', 403);
        }
    }
}

/**
 * The page with its three data seams answered by the test: who grants the
 * bundle, the user's boundary, and the names.
 */
class BundlePagesPage extends BundleManagement
{
    /** @var array class => ids */
    public $grantors = [];
    /** @var array node => ids|null */
    public $scopes = [];
    protected function _grantorIds($class, $field)
    {
        return $this->grantors[$class] ?? [];
    }
    protected function _scopeFor($node)
    {
        return $this->scopes[$node] ?? null;
    }
    protected function _grantNames($node, array $ids)
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $node . '-' . $id;
        }
        return $out;
    }
}

/**
 * Builds a page without its constructor and gives it an object.
 *
 * @param string $class the page class
 * @param object $obj   the object it edits
 *
 * @return object
 */
function pageWith($class, $obj)
{
    $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $ref = new \ReflectionProperty('FOG\\Base\\FOGPage', 'obj');
    $ref->setAccessible(true);
    $ref->setValue($page, $obj);
    return $page;
}

/**
 * Runs one page method and returns what it echoed.
 *
 * @param object $page   the page
 * @param string $method the method
 *
 * @return string
 */
function captured($page, $method)
{
    ob_start();
    try {
        $page->{$method}();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
}

// 1. splitByScope: the one place the filter lives.
list($vis, $hid) = BundleManagement::splitByScope([1, 2, 3, 4], null);
$t->check('no boundary: every id visible, none hidden', [1, 2, 3, 4] === $vis && 0 === $hid);
list($vis, $hid) = BundleManagement::splitByScope([1, 2, 3, 4], [2, 4, 9]);
$t->check('a boundary keeps only the ids in scope', [2, 4] === $vis);
$t->check('a boundary counts the others', 2 === $hid);
list($vis, $hid) = BundleManagement::splitByScope([1, 2], []);
$t->check('an empty scope is deny-all, not no boundary', [] === $vis && 2 === $hid);

// 1b. The list counts. HookManager refuses a listener that is not a Hook
// or a closure, and only logs the refusal, so a page method registered as
// [$this, 'listCounts'] never ran and the list columns stayed empty. The
// real constructor registers on a fresh HookManager; the test reads back
// what it stored, asks acceptListener() about it, and fires the event.
$hooks = new \FOG\Base\HookManager();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
// The list sub: an edit sub with no id makes the constructor exit.
$GLOBALS['sub'] = 'list';
new BundleManagement();
$GLOBALS['sub'] = 'edit';
$dataRef = new \ReflectionProperty(\FOG\Base\HookManager::class, 'data');
$dataRef->setAccessible(true);
$registered = (array)($dataRef->getValue($hooks)['AJAX_DATA_DISPLAY_CHANGE'] ?? []);
$t->check(
    'the constructor registers a closure for AJAX_DATA_DISPLAY_CHANGE',
    1 === count($registered) && $registered[0] instanceof \Closure
);
$accept = new \ReflectionMethod(\FOG\Base\HookManager::class, 'acceptListener');
$accept->setAccessible(true);
$accepted = count($registered) > 0;
try {
    foreach ($registered as $listener) {
        $accept->invoke($hooks, $listener);
    }
} catch (\Throwable $e) {
    $accepted = false;
}
$t->check('HookManager accepts the listener the constructor registers', $accepted);
$listJson = json_encode(['data' => [['id' => 1], ['id' => 2]]]);
try {
    $hooks->processEvent(
        'AJAX_DATA_DISPLAY_CHANGE',
        ['data' => &$listJson, 'childClass' => 'Bundle']
    );
} catch (\Throwable $e) {
    // A listener that cannot run adds nothing; the check below says so.
}
$listRows = json_decode($listJson, true)['data'] ?? [];
$t->check(
    'processEvent writes the six count columns back into each row',
    2 === count($listRows)
    && [] === array_diff(
        ['softwareCount', 'snapinCount', 'printerCount', 'groupCount', 'hostCount', 'modelCount'],
        array_keys($listRows[0]),
        array_keys($listRows[1])
    )
);

// 2. The Granted to tab.
$stub = new BundlePagesStubBundle();
$page = pageWith('BundlePagesPage', $stub);
$page->grantors = [
    'groupbundleassociation' => [1, 9, 10],
    'bundleassociation' => [7, 8]
];
$page->scopes = ['group' => [1, 2, 3], 'host' => [7]];
$out = captured($page, 'bundleGrantedTo');
$t->check('an in-scope group is listed', false !== strpos($out, 'group-1'));
$t->check('an out-of-scope group is not listed', false === strpos($out, 'group-9') && false === strpos($out, 'group-10'));
$t->check(
    'the groups card says how many are outside',
    false !== strpos($out, '2 more outside your sites')
);
$t->check('an in-scope host is listed', false !== strpos($out, 'host-7'));
$t->check('an out-of-scope host is not listed', false === strpos($out, 'host-8'));
$t->check(
    'the hosts card says how many are outside',
    false !== strpos($out, '1 more outside your sites')
);
$page->scopes = ['group' => null, 'host' => null];
$out = captured($page, 'bundleGrantedTo');
$t->check(
    'a user with no boundary sees every group and host',
    false !== strpos($out, 'group-9') && false !== strpos($out, 'group-10')
    && false !== strpos($out, 'host-8')
);
$t->check('a user with no boundary sees no count line', false === strpos($out, 'more outside your sites'));
$page->grantors = [];
$out = captured($page, 'bundleGrantedTo');
$t->check('no grantor says so, with no count', false !== strpos($out, 'Not granted to any group.') && false === strpos($out, 'more outside'));
// A hardware model that grants the bundle (#3178) is listed on its own card,
// whatever the user's site boundary: a model is not site-scoped.
$t->check(
    'no model grantor says so on the models card',
    false !== strpos($out, 'Hardware models that grant this bundle')
    && false !== strpos($out, 'Not granted to any hardware model.')
);
$page->grantors = ['hardwaremodelbundleassociation' => [3]];
$page->scopes = ['group' => [1], 'host' => [7]];
$out = captured($page, 'bundleGrantedTo');
$t->check(
    'a granting model is listed on the models card, with no outside count',
    false !== strpos($out, 'id="bundle-granted-models"')
    && false !== strpos($out, 'hardwaremodel-3')
    && false !== strpos($out, 'node=hardwaremodel&sub=edit&id=3')
    && false === strpos($out, 'more outside your sites')
);

// 3. The locked add.
$callout = 'This bundle is granted to hosts outside your sites. '
    . 'Only an administrator with access to those sites can change its items '
    . 'or delete it.';
foreach ([
    'bundleSnapins' => 'bundle-snapin',
    'bundlePrinters' => 'bundle-printer'
] as $method => $slug) {
    $stub->outside = true;
    $out = captured(pageWith('BundlePagesPage', $stub), $method);
    $t->check("$method shows the callout when locked", false !== strpos($out, $callout));
    // Each item tab prints the callout, so it must not carry an id.
    $t->check("$method's callout has no id", false === strpos($out, 'id="bundle-add-locked"'));
    $t->check(
        "$method renders Add selected disabled when locked",
        1 === preg_match('/<button id="' . $slug . '-send"[^>]*disabled="disabled"/', $out)
    );
    $t->check(
        "$method renders Remove selected disabled when locked",
        1 === preg_match('/<button id="' . $slug . '-remove"[^>]*disabled="disabled"/', $out)
    );
    $t->check(
        "$method renders Save order disabled when locked",
        1 === preg_match('/<button id="' . $slug . '-order-save"[^>]*disabled="disabled"/', $out)
    );
    $t->check("$method has no Create New button when locked", false === strpos($out, $slug . '-create'));
    $stub->outside = false;
    $out = captured(pageWith('BundlePagesPage', $stub), $method);
    $t->check("$method shows no callout when not locked", false === strpos($out, $callout));
    $t->check(
        "$method renders Remove selected and Save order enabled when not locked",
        1 === preg_match('/<button id="' . $slug . '-remove"/', $out)
        && 1 !== preg_match('/<button id="' . $slug . '-remove"[^>]*disabled/', $out)
        && 1 === preg_match('/<button id="' . $slug . '-order-save"/', $out)
        && 1 !== preg_match('/<button id="' . $slug . '-order-save"[^>]*disabled/', $out)
    );
    $t->check(
        "$method renders Add selected enabled when not locked",
        1 === preg_match('/<button id="' . $slug . '-send"/', $out)
        && 1 !== preg_match('/<button id="' . $slug . '-send"[^>]*disabled/', $out)
    );
}
$stub->outside = true;
$out = captured(pageWith('BundlePagesPage', $stub), 'bundleSoftware');
$t->check('bundleSoftware shows the callout when locked', false !== strpos($out, $callout));
$t->check(
    'bundleSoftware renders Link software disabled when locked',
    1 === preg_match('/<button id="bundle-software-link"[^>]*disabled="disabled"/', $out)
);
$t->check(
    'bundleSoftware renders the grid read-only and Save changes disabled when locked',
    false !== strpos($out, 'data-can-edit="0"')
    && 1 === preg_match('/<button id="bundle-software-save"[^>]*disabled="disabled"/', $out)
);
$out = captured(pageWith('BundlePagesPage', $stub), 'bundleGeneral');
$t->check(
    'bundleGeneral renders Delete disabled and Update enabled when locked',
    1 === preg_match('/<button id="general-delete"[^>]*disabled="disabled"/', $out)
    && 1 !== preg_match('/<button id="general-send"[^>]*disabled/', $out)
);
$stub->outside = false;
$out = captured(pageWith('BundlePagesPage', $stub), 'bundleGeneral');
$t->check(
    'bundleGeneral renders Delete enabled when not locked',
    1 === preg_match('/<button id="general-delete"/', $out)
    && 1 !== preg_match('/<button id="general-delete"[^>]*disabled/', $out)
);
$out = captured(pageWith('BundlePagesPage', $stub), 'bundleSoftware');
$t->check(
    'bundleSoftware renders the grid editable and Save enabled when not locked',
    false !== strpos($out, 'data-can-edit="1"')
    && 1 !== preg_match('/<button id="bundle-software-save"[^>]*disabled/', $out)
);
$t->check('bundleSoftware shows no callout when not locked', false === strpos($out, $callout));
$t->check(
    'bundleSoftware renders the software grid for the bundle node',
    false !== strpos($out, 'id="bundle-software-grid"')
);

// 3b. The posts that change the item list refuse before any write when a
// grantor is outside the user's sites: an order save, a state change, and
// (through Bundle::removeItems(), pinned in bundle-grant-scope.test.php) a
// remove. The delete is Bundle::destroy(), pinned there too.
$writesTo = new \stdClass();
$writesTo->n = 0;
$priorResponder = $db->responder;
$db->responder = function ($sql, $params) use ($writesTo) {
    if (preg_match('/^\s*(UPDATE|INSERT|DELETE)\b/i', $sql)) {
        ++$writesTo->n;
    }
    return null;
};
/**
 * Calls a private page method; returns [exception code or 0, write count].
 *
 * @param object $page   the page
 * @param string $method the private method
 * @param array  $args   its arguments
 * @param object $counts the write counter
 *
 * @return array
 */
function privatePost($page, $method, array $args, $counts)
{
    $counts->n = 0;
    $m = new \ReflectionMethod(BundleManagement::class, $method);
    $m->setAccessible(true);
    $code = 0;
    try {
        $m->invokeArgs($page, $args);
    } catch (\Exception $e) {
        $code = $e->getCode();
    }
    return [$code, $counts->n];
}
foreach ([
    '_setItemOrder' => ['snapin', [3, 4]],
    '_setSoftwareStates' => [['5' => 'absent']]
] as $method => $args) {
    $stub->outside = true;
    list($code, $writes) = privatePost(pageWith('BundlePagesPage', $stub), $method, $args, $writesTo);
    $t->check("$method refuses with 403 and writes nothing when locked", 403 === $code && 0 === $writes);
    $stub->outside = false;
    list($code, $writes) = privatePost(pageWith('BundlePagesPage', $stub), $method, $args, $writesTo);
    $t->check("$method writes when no grantor is outside the sites", 0 === $code && $writes > 0);
}
$db->responder = $priorResponder;

// 4. The edit view carries the five tabs, and the post reaches each.
$src = file_get_contents($root . '/src/Pages/BundleManagement.php');
foreach (['bundle-general', 'bundle-software', 'bundle-snapin', 'bundle-printer', 'bundle-granted'] as $tab) {
    $t->check("the edit view has the $tab tab", false !== strpos($src, "'id' => '$tab'"));
}
foreach (['bundleGeneralPost', 'bundleSoftwarePost', 'bundleSnapinPost', 'bundlePrinterPost'] as $post) {
    $t->check("editPost reaches $post", false !== strpos($src, '$this->' . $post . '()'));
}
$t->check(
    'a new item reaches Bundle::addItems() with its type',
    false !== strpos($src, '$this->obj->addItems($type, $items)')
    && false !== strpos($src, '_itemsPost(BundleItem::TYPE_SOFTWARE')
    && false !== strpos($src, '_itemsPost(BundleItem::TYPE_SNAPIN')
    && false !== strpos($src, '_itemsPost(BundleItem::TYPE_PRINTER')
);
$t->check(
    'the Granted to tab asks Authorization for the boundary of each node',
    false !== strpos($src, 'Authorization::scopedObjectIDs($node)')
);

// 5. The group and host Bundles tabs.
$groupSrc = file_get_contents($root . '/src/Pages/GroupManagement.php');
$hostSrc = file_get_contents($root . '/src/Pages/HostManagement.php');
$t->check("the group edit view has the group-bundle tab", false !== strpos($groupSrc, "'id' => 'group-bundle'"));
$t->check("the host edit view has the host-bundle tab", false !== strpos($hostSrc, "'id' => 'host-bundle'"));
$t->check(
    "a new group bundle reaches Group::addBundles()",
    1 === preg_match("/assocPost\\(\\s*'addBundles',\\s*'removeBundles'/", $groupSrc)
);
$t->check(
    "a new host bundle reaches Host::addBundles()",
    1 === preg_match("/assocPost\\(\\s*'addBundles',\\s*'removeBundles'/", $hostSrc)
);
$grp = new class {
    public function get($key)
    {
        return 'id' === $key ? 4 : '';
    }
};
$GLOBALS['node'] = 'group';
$out = captured(pageWith('FOG\\Pages\\GroupManagement', $grp), 'groupBundles');
$t->check('the group Bundles tab renders its grid', false !== strpos($out, 'group-bundle-table'));
$t->check('the group Bundles tab renders Add selected', false !== strpos($out, 'id="group-bundle-send"'));
$t->check('the group Bundles tab renders its order list', false !== strpos($out, 'group-bundle-order-list'));
$GLOBALS['node'] = 'host';
$out = captured(pageWith('FOG\\Pages\\HostManagement', $grp), 'hostBundles');
$t->check('the host Bundles tab renders its grid', false !== strpos($out, 'host-bundle-table'));
$t->check('the host Bundles tab renders Add selected', false !== strpos($out, 'id="host-bundle-send"'));
$t->check('the host Bundles tab renders its order list', false !== strpos($out, 'host-bundle-order-list'));

// 6. The menu entry: after Software, only with bundle.view.
$GLOBALS['node'] = 'home';
/**
 * Builds the sidebar for a user holding these permissions.
 *
 * @param array $perms the permission names
 *
 * @return string
 */
function sidebarFor(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $main = [];
    $hook = [];
    return (string)\FOG\Base\FOGPage::buildMainMenuItems($main, $hook);
}
$withBundle = sidebarFor(['host.view', 'software.view', 'bundle.view']);
$without = sidebarFor(['host.view', 'software.view']);
$t->check('the sidebar lists Bundles with bundle.view', false !== strpos($withBundle, 'node=bundle'));
$t->check('the sidebar hides Bundles without bundle.view', false === strpos($without, 'node=bundle'));
// The sidebar is laid out in sections (FOGPage::_menuSections()): in the
// Agent section Bundles comes right BEFORE Software, not after it as it did in
// the old flat list. Nothing else may sit between the two entries.
$bAt = strpos($withBundle, 'node=bundle');
$swAt = strpos($withBundle, 'node=software');
$t->check(
    'Bundles sits right before Software',
    false !== $bAt && false !== $swAt && $bAt < $swAt
    && false === strpos(
        substr($withBundle, $bAt + 5, $swAt - $bAt - 5),
        'node='
    )
);

// The bundle order writes go through setBundleOrder() (via assocPost), as the
// snapin order does, and each renumbers only the edited owner's rows.
$t->check(
    'hostBundlePost and groupBundlePost write the order through setBundleOrder',
    1 === preg_match("/function hostBundlePost\\(\\).*?'setBundleOrder',\\s*'bundleorder'/s", $hostSrc)
    && 1 === preg_match("/function groupBundlePost\\(\\).*?'setBundleOrder',\\s*'bundleorder'/s", $groupSrc)
);
// The log holds only SQL text, so the responder records each UPDATE with
// its bound values: an UPDATE that dropped the owner from its WHERE would
// renumber every owner's row for that bundle, and only the values show it.
// An object, not a by-reference array: the responder appends to it, and
// phpstan can see an object change where it cannot see a reference.
$updates = new \stdClass();
$updates->rows = [];
$priorResponder = $db->responder;
$db->responder = function ($sql, $params) use ($updates) {
    if (preg_match('/^\s*UPDATE\b/i', $sql)) {
        $updates->rows[] = [$sql, array_map('strval', array_values((array)$params))];
    }
    return null;
};
/**
 * True when $expected UPDATEs were recorded, and each is on $table, filters
 * on $ownerColumn in its WHERE, and binds $ownerID.
 *
 * @param \stdClass  $recorder    the object whose `rows` array holds
 *                                [sql, bound values] per UPDATE
 * @param int        $expected    the number of UPDATEs expected
 * @param string     $table       the table every UPDATE must be on
 * @param string     $ownerColumn the owner column the WHERE must filter on
 * @param int|string $ownerID     the owner id the UPDATE must bind
 *
 * @return bool
 */
function bundleOrderOwnerPinned(\stdClass $recorder, $expected, $table, $ownerColumn, $ownerID)
{
    $updates = (array)$recorder->rows;
    if ($expected !== count($updates)) {
        return false;
    }
    foreach ($updates as list($sql, $values)) {
        $where = (string)stristr($sql, 'WHERE');
        if (false === strpos($sql, 'UPDATE `' . $table . '`')
            || false === strpos($where, $ownerColumn)
            || !in_array((string)$ownerID, $values, true)
        ) {
            return false;
        }
    }
    return count($updates) > 0;
}
(new \FOG\Items\Host())->set('id', 7)->setBundleOrder([12, 0, '13']);
$t->check(
    'Host::setBundleOrder updates only host 7 baSequence, skipping a bad id',
    bundleOrderOwnerPinned($updates, 2, 'bundleAssoc', 'baHostID', 7)
);
$updates->rows = [];
(new \FOG\Items\Group())->set('id', 9)->setBundleOrder([12, 13]);
$t->check(
    'Group::setBundleOrder updates only group 9 gbaSequence',
    bundleOrderOwnerPinned($updates, 2, 'groupBundleAssoc', 'gbaGroupID', 9)
);
$db->responder = $priorResponder;

$t->finish();
