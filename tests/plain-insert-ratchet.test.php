<?php
/**
 * Every user-facing create is a plain INSERT (#2756), and stays so.
 *
 * FOGController::save() of a new object is INSERT ... ON DUPLICATE KEY UPDATE
 * unless the object is plainInsert(). A create that a person or an API client
 * asks for must be a plain INSERT, or a taken unique value silently replaces a
 * stored row. This is the ratchet over the three places such a create is
 * written: Route.php, the import loop in FOGPage::importText(), and the
 * addPost() methods of the pages.
 *
 *  - Route.php: every function that calls ->save() either calls plainInsert()
 *    too, or is in $routeExempt with its reason.
 *  - importText() sets plainInsert() on each row's new object.
 *  - Every addPost() routes its new object through savePlainInsert(), also by
 *    way of saveNewWithSite(), or goes through Snapin::uploadAndCreate(),
 *    which sets plainInsert() itself.
 *    No addPost() calls ->save() directly.
 *  - The exempt list only shrinks: an entry whose function no longer saves
 *    fails, so a stale reason cannot stay, and a new function that saves
 *    fails until it sets plainInsert() or is named here with a reason.
 *
 * Source shape, no database. The behavior is proved in
 * tests/duplicate-key-model-db.test.php and tests/api-duplicate-create-409-db.test.php.
 *
 * Usage: php tests/plain-insert-ratchet.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

$t = new FogChecks();
$src = dirname(__DIR__) . '/packages/web/src';

/**
 * The functions of a source file with their text, by name.
 *
 * @param string $file The file.
 *
 * @return array name => text (a name that repeats keeps the last)
 */
function ratchetFunctions($file)
{
    $text = (string)file_get_contents($file);
    $out = [];
    if (!preg_match_all('/^    (?:public |protected |private )?(?:static )?function (\w+)\s*\(/m', $text, $m, PREG_OFFSET_CAPTURE)) {
        return $out;
    }
    $n = count($m[0]);
    for ($i = 0; $i < $n; $i++) {
        $start = $m[0][$i][1];
        $end = $i + 1 < $n ? $m[0][$i + 1][1] : strlen($text);
        $out[$m[1][$i][0]] = substr($text, $start, $end - $start);
    }

    return $out;
}

// Route.php. Each save that is not a create has its reason.
$routeExempt = [
    '_saveEdited' => 'saves the object edit() or _joiningUpdate() loaded: an UPDATE, never a create',
    'pluginInstall' => 'saves the plugin row it loaded, to set state and installed',
];
// Every router file (ADR 0066). Api classes come first, so the real body
// wins over the Route forwarder of the same name.
$route = [];
foreach (fogRouteFiles() as $routerFile) {
    $route += ratchetFunctions($routerFile);
}
// create() saves the object that _checkedCreate() made, and that one sets the mode.
$made = strpos($route['create'], 'list($class, $site, $poolID) = self::_checkedCreate(');
$t->check('create() saves what _checkedCreate() made', false !== $made && $made < strpos($route['create'], '->save()'));
$route['create'] .= $route['_checkedCreate'];
$saving = [];
foreach ($route as $name => $body) {
    if (false !== strpos($body, '->save()')) {
        $saving[] = $name;
    }
}
$unset = [];
foreach ($saving as $name) {
    if (!isset($routeExempt[$name]) && false === strpos($route[$name], 'plainInsert()')) {
        $unset[] = $name;
    }
}
$t->check('every Route function that saves sets plainInsert() or is exempt: ' . implode(',', $unset), [] === $unset);
$stale = [];
foreach ($routeExempt as $name => $why) {
    if (!isset($route[$name]) || false === strpos($route[$name], '->save()')) {
        $stale[] = $name;
    }
}
$t->check('no exempt Route function is stale: ' . implode(',', $stale), [] === $stale);
$t->check('create() and _joiningCreate() set the mode', false !== strpos($route['create'], '->plainInsert()') && false !== strpos($route['_joiningCreate'], '->plainInsert()'));
$t->check('create() and joining() answer DuplicateKey', false !== strpos($route['create'], 'catch (DuplicateKey') && false !== strpos($route['joining'], 'catch (DuplicateKey'));
$t->check('createSnapinWithFile() answers DuplicateKey', false !== strpos($route['createSnapinWithFile'], 'catch (DuplicateKey'));

// The import loop.
$page = ratchetFunctions($src . '/Base/FOGPage.php');
$t->check('importText() sets plainInsert() on each new row object', 1 === preg_match('/new \$childClass\(\);\s*(?:\/\/[^\n]*\n\s*)*\$Item->plainInsert\(\);/', $page['importText']));
$t->check('importText() answers DuplicateKey per row', false !== strpos($page['importText'], 'catch (DuplicateKey'));

// The addPost() methods.
$seen = 0;
$bad = [];
foreach (glob($src . '/Pages/*.php') as $file) {
    $fns = ratchetFunctions($file);
    if (!isset($fns['addPost'])) {
        continue;
    }
    $seen++;
    $body = $fns['addPost'];
    $ok = false !== strpos($body, 'savePlainInsert(')
        || false !== strpos($body, '$this->saveNewWithSite(')
        || false !== strpos($body, 'Snapin::uploadAndCreate(')
        // The page of the client modules refuses a create (#4043).
        || false !== strpos($body, '$this->_notOffered();');
    // The Manufacturers page sets plainInsert() on the new row itself and
    // answers the DuplicateKey as a 409 through HardwareCatalogJson::failure()
    // (savePlainInsert() would turn that into a 400). A plainInsert() before
    // the save() and the failure() mapper is the same guarantee.
    $ownMapper = 1 === preg_match('/->plainInsert\(\)\s*->set\(/', $body)
        && false !== strpos($body, 'HardwareCatalogJson::failure(');
    if (($ownMapper && !$ok)) {
        continue;
    }
    if (!$ok || 1 === preg_match('/->save\(\)/', $body)) {
        $bad[] = basename($file, '.php');
    }
}
$t->check("all $seen addPost() methods are plain INSERT creates: " . implode(',', $bad), 21 === $seen && [] === $bad);
$items = ratchetFunctions($src . '/Items/Snapin.php');
$t->check('Snapin::uploadAndCreate() sets plainInsert() before save()', 1 === preg_match('/plainInsert\(\);\s*try \{\s*\$saved = \$Snapin->save\(\)/', $items['uploadAndCreate']));
$base = ratchetFunctions($src . '/Base/FOGPage.php');
$t->check('savePlainInsert() sets the mode and saves', false !== strpos($base['savePlainInsert'], '->plainInsert()') && false !== strpos($base['savePlainInsert'], '->save()'));
// The create of an object that belongs to a site (#3414).
$withSite = ratchetFunctions($src . '/Base/FOGPagePost.php')['saveNewWithSite'] ?? '';
$t->check('saveNewWithSite() saves through savePlainInsert() only', false !== strpos($withSite, 'self::savePlainInsert(') && false === strpos($withSite, '->save()'));

// Machine and page creates (#2928). Each of these saved a NEW row with the
// upsert, so a taken unique value merged into the row that held it. Each is a
// plain INSERT now and answers the clash with a catch of its own.
/**
 * The text of one top-level function of a script (the node installer's).
 *
 * @param string $file The file.
 * @param string $name The function.
 *
 * @return string '' when it is not there
 */
function ratchetTopFunction($file, $name)
{
    $text = (string)file_get_contents($file);
    $start = strpos($text, "\nfunction $name(");
    if (false === $start) {
        return '';
    }
    $next = preg_match('/\n\/\*\*\n(?:[^\n]*\n)*?function \w+\(/', $text, $m, PREG_OFFSET_CAPTURE, $start + 1)
        ? $m[0][1]
        : strlen($text);

    return substr($text, $start, $next - $start);
}
$creates = [
    ['Boot/Registration', '_fullReg'],
    ['Boot/Registration', '_quickRegAuto'],
    ['Boot/Registration', '_quickReg'],
    ['Client/RegisterClient', 'json'],
    ['Agent/Enrollment', '_createPendingHost'],
    ['Pages/StorageNodeManagement', 'storagenodeAddressesPost'],
    ['Pages/FosSecretManagement', '_write'],
];
foreach ($creates as list($file, $fn)) {
    $fns = ratchetFunctions($src . '/' . $file . '.php');
    $body = $fns[$fn] ?? '';
    $t->check("$file::$fn() sets plainInsert()", false !== strpos($body, '->plainInsert('));
    // The three registrations share one save.
    $save = 'Boot/Registration' === $file && false !== strpos($body, 'self::_saveNewHost(')
        ? ($fns['_saveNewHost'] ?? '')
        : $body;
    $t->check("$file::$fn() answers DuplicateKey", false !== strpos($save, 'catch (DuplicateKey'));
}
// No exemption: RegisterClient::json() creates a host only for a name no host
// holds, so its plainInsert() is unconditional. A host found by name takes
// pending MACs only.
$clientJson = ratchetFunctions($src . '/Client/RegisterClient.php')['json'] ?? '';
$t->check(
    'RegisterClient::json() calls plainInsert() unconditionally',
    1 === preg_match('/->plainInsert\(\)/', $clientJson)
    && false === strpos($clientJson, 'plainInsert(!')
    && false === strpos($clientJson, '$reRegister')
);
$saveGroup = ratchetFunctions($src . '/Pages/HostManagement.php')['saveGroup'] ?? '';
$t->check('HostManagement::saveGroup() creates a group through saveNewWithSite()', false !== strpos($saveGroup, "\$this->saveNewWithSite('group', \$New,"));
$t->check('HostManagement::saveGroup() never saves a new group directly', false === strpos($saveGroup, '$New->save()'));
$node = ratchetTopFunction($src . '/../maintenance/create_update_node.php', 'registerNewNode');
$t->check('registerNewNode() is found', '' !== $node);
$t->check('registerNewNode() sets plainInsert()', false !== strpos($node, '->plainInsert()'));
$t->check('registerNewNode() answers DuplicateKey', false !== strpos($node, 'catch (DuplicateKey'));

$t->finish();
