<?php
/**
 * The DHCP scopes page wiring that guards a security property: the permission
 * of the read and of the write, CSRF, the escaping, the menu entry, the JS file
 * and a message for every validator code.
 *
 * #2313. tests/network-scopes-validator.test.php runs the validator. What it
 * cannot see is a gate that was never wired up, so each check here is one of
 * those, and each fails when the line it pins is taken out.
 *
 * Usage: php tests/network-scopes-wiring.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Pages\NetworkManagement;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-scopes-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$pageSrc = $src('src/Pages/NetworkManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- Permissions, through the real resolvers ---------------------------
$t->check(
    'sub netscopes on a POST needs settings.edit',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netscopes', true)
);
$t->check(
    'and on a GET settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netscopes', false)
);
$t->check(
    'Authorization.php does not name the sub, so no override was added',
    false === stripos($src('src/Auth/Authorization.php'), 'netscopes')
);

// ---- Not a REST class, and no upsert ---------------------------------------
$t->check(
    'networkscope is not in Route::$validClasses',
    !in_array('networkscope', array_map('strtolower', Route::$validClasses), true)
);
$mgrCode = (string)preg_replace(
    ['#/\*.*?\*/#s', '#//[^\n]*#'],
    '',
    $src('src/Managers/NetworkScopeManager.php')
);
$t->check(
    'the manager has no upsert: no ON DUPLICATE KEY, REPLACE or INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE/i', $mgrCode)
);

// ---- The save --------------------------------------------------------------
$post = methodBody($pageSrc, 'netscopesPost');
$t->check('the write checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the write checks settings.edit itself, before it reads anything',
    strpos($post, "Authorization::can('settings.edit')") < strpos($post, 'filter_input(')
    && false !== strpos($post, 'HTTP_FORBIDDEN')
);
$t->check(
    'the write validates with NetworkScopes::validate() and stores only result[values]',
    false !== strpos($post, 'NetworkScopes::validate(')
    && false !== strpos($post, "\$values = \$result['values']")
    && false !== strpos($post, '$manager->add($values,')
    && false !== strpos($post, '$manager->edit($id, $values)')
);
$t->check(
    'the write reads storageNodeIDs as an array, checks it with NetworkScopes::storageNodes() against the nodes that exist, puts an error on storageNodeIDs, and stores the ids',
    1 === preg_match('/filter_input\(\s*INPUT_POST,\s*\'storageNodeIDs\',\s*FILTER_UNSAFE_RAW,\s*FILTER_REQUIRE_ARRAY\s*\)/', $post)
    && 1 === preg_match('/false === \$postedNodes\s*\? \[\'ids\' => \[\], \'error\' => \'invalid\'\]\s*: NetworkScopes::storageNodes\(\s*\$postedNodes,\s*array_keys\(\$this->_storageNodes\(\)\)\s*\)/', $post)
    && false !== strpos($post, "\$errors['storageNodeIDs'] = \$nodeCheck['error']")
    && false !== strpos($post, "'storageNodeIDs' => \$nodeCheck['ids']")
);
$t->check(
    'the write gives the validator the VLAN rows, so a direct scope cannot name an unconfirmed VLAN',
    1 === preg_match('/NetworkScopes::validate\(.*?\(new NetworkVlanManager\(\)\)->listing\(\)\s*\);/s', $post)
);
$t->check(
    'the write leaves the row being edited out of the other rows, and catches the duplicate key',
    false !== strpos($post, "'edit' !== \$action || \$other['id'] !== \$id")
    && false !== strpos($post, 'NetworkScopeManager::duplicateField($ex)')
);
$t->check(
    'the write reads the request with filter_input(), never $_REQUEST or $_POST',
    false === strpos($post, '$_REQUEST') && false === strpos($post, '$_POST')
);

// ---- The page ---------------------------------------------------------------
$page = methodBody($pageSrc, 'netscopes');
$t->check(
    'netscopes() sets its title and does not redirect',
    false !== strpos($page, "\$this->title = _('DHCP Scopes');")
    && false === strpos($page, 'redirect(')
);
$t->check(
    'the limited-entry count of each row comes from ONE menuCounts() read, taken before the rows',
    1 === substr_count($page, '->menuCounts()')
    && strpos($page, '->menuCounts()') < strpos($page, 'foreach ($scopeRows as $r)')
    && false !== strpos($page, "(int)(\$menuCounts[(int)\$r['id']] ?? 0)")
    && false !== strpos($page, "\$e(_('Limited menu entries'))")
);
$t->check(
    'every value of a row goes through $e()',
    false !== strpos($page, "\$e(\$r['name'])")
    && false !== strpos($page, "\$e(\$r['description'])")
    && false !== strpos($page, "\$e(\$r['kind'])")
    && false !== strpos($page, "\$e(\$r['interface'])")
    && false !== strpos($page, "\$e(\$r['network'])")
    && false !== strpos($page, "\$e(\$r['rangeStart'])")
    && false !== strpos($page, "\$e(\$r['rangeEnd'])")
    && false !== strpos($page, "\$e(\$r['router'])")
    && false !== strpos($page, "\$e(\$r['dns'])")
    && false !== strpos($page, "\$e(\$r['message'])")
    && false !== strpos($page, "\$e(\$this->_netStateLabel(\$r['state']))")
);
$t->check(
    'and no text field of a row is used outside $e() (numbers are cast)',
    0 === preg_match_all(
        "/(?<!\\\$e\()(?<!\\\$e\(\\\$kinds\[)\\\$r\['(name|description|interface|network|rangeStart|rangeEnd|router|dns|message)'\]\s*\./",
        $page
    )
);
$t->check(
    'the primary network is the first row, read-only, with a link to Network Settings',
    strpos($page, 'id="scopePrimary"') < strpos($page, 'foreach ($scopeRows as $r)')
    && false !== strpos($page, '?node=network&sub=netsettings')
);
$t->check(
    'the buttons exist only for settings.edit on a server that can save a scope',
    false !== strpos($page, "Authorization::can('settings.edit') && '' === \$reason")
);
$modals = methodBody($pageSrc, '_scopeModals');
$t->check(
    'Add and Save are btn-primary float-end, Cancel is btn-outline-secondary float-start, Delete is btn-danger',
    false !== strpos($page, "'btn btn-primary float-end'")
    && false !== strpos($modals, "'btn btn-outline-secondary float-start'")
    && false !== strpos($modals, "'btn btn-danger float-end'")
    && false !== strpos($page, 'btn btn-danger '
        . "'\n                    . 'btn-sm scope-delete")
);

// ---- The JS file, loaded on its own sub ---------------------------------
$jsPath = $web . '/management/js/fog/network/fog.network.netscopes.js';
$t->check('the page script exists, named by the fog.<node>.<sub>.js convention', is_file($jsPath));
$js = $src('management/js/fog/network/fog.network.netscopes.js');
$t->check(
    'the script posts to sub=netscopes and holds the save, delete and toggle',
    false !== strpos($js, 'sub=netscopes')
    && false !== strpos($js, '#scopeSave')
    && false !== strpos($js, '#scopeDeleteConfirm')
    && false !== strpos($js, '.scope-toggle')
);
$t->check('the script has no setTimeout chain', false === strpos($js, 'setTimeout'));
$pageClass = $src('src/Base/Page.php');
$t->check(
    'Page.php names the script nowhere, so only the convention loads it, on its own sub',
    false === strpos($pageClass, 'netscopes')
    && false !== strpos($pageClass, '"js/fog/{$node}/fog.{$node}.{$subset}.js"')
);
$t->check(
    'and no other script of the network node names the form',
    false === strpos($src('management/js/fog/network/fog.network.netreservations.js'), 'scopeSave')
    && false === strpos($src('management/js/fog/network/fog.network.netleases.js'), 'scopeSave')
);

// ---- The menu --------------------------------------------------------------
foreach (['src/Base/FOGPage.php', 'src/Hooks/SubMenuData.php'] as $file) {
    $t->check(
        "$file lists DHCP Scopes after Reservations, then VLANs, DNS Names and Settings",
        1 === preg_match(
            "/'netreservations' => _\('Reservations'\),\s*'netscopes' => _\('DHCP Scopes'\),\s*'netrelay' => _\('Routing and Relay'\),\s*'netvlans' => _\('VLANs'\),\s*'netdns' => _\('DNS Names'\),\s*'netsettings' => _\('Settings'\)/",
            $src($file)
        )
    );
}

// ---- A message for every validator code ----------------------------------
$doc = $src('src/Net/NetworkScopes.php');
$codes = [];
if (preg_match('/A code is one of:(.*?)\*\/|A code is one of:(.*?)\n     \*\s*\n/s', $doc, $m)) {
    $list = (string)preg_replace('/[\s*]+/', ' ', $m[1] . ($m[2] ?? ''));
    $list = (string)preg_replace('/@param.*$/s', '', $list);
    foreach (preg_split('/[\s,.]+/', $list) as $word) {
        if (preg_match('/^[a-z_]+$/', $word) && 'a' !== $word) {
            $codes[] = $word;
        }
    }
}
$t->check('the validator docblock lists its codes (found ' . count($codes) . ')', count($codes) >= 20);
$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$method = new \ReflectionMethod(NetworkManagement::class, '_netScopeError');
$method->setAccessible(true);
$fallback = $method->invoke($page, 'no_such_code');
$errorBody = methodBody($pageSrc, '_netScopeError');
$unmapped = [];
foreach ($codes as $code) {
    $text = $method->invoke($page, $code);
    // 'invalid' is worded the same as the fallback, so it must have its case.
    if ('' === $text
        || ($text === $fallback && false === strpos($errorBody, "case '$code':"))
    ) {
        $unmapped[] = $code;
    }
}
$t->check(
    'every validate() code has its own message, none is the generic fallback'
    . ([] === $unmapped ? '' : ' (missing: ' . implode(', ', $unmapped) . ')'),
    [] === $unmapped
);
// The codes the validator really returns, read from the code, not the docblock.
$emitted = [];
preg_match_all("/(?:errors\[[^\]]+\]\s*=|return\s+|\\\$code\s*=)\s*'([a-z_]+)'/", $doc, $mm);
foreach ($mm[1] as $word) {
    $emitted[$word] = true;
}
$missing = [];
foreach (array_keys($emitted) as $code) {
    if (in_array($code, ['pending', 'yes', 'direct', 'relay', 'dnsmasq'], true)) {
        continue;
    }
    if (!in_array($code, $codes, true)) {
        $missing[] = $code;
    }
}
$t->check(
    'and every code the validator source assigns is in that list'
    . ([] === $missing ? '' : ' (not listed: ' . implode(', ', $missing) . ')'),
    [] === $missing
);

// ---- IPv6 scopes: the form, the list and the script (#2313) --------------
$modals = new \ReflectionMethod(NetworkManagement::class, '_scopeModals');
$modals->setAccessible(true);
$html = (string)$modals->invoke(
    $page,
    ['NET_interface' => 'no-such-if'],
    [],
    [
        9 => ['name' => '<b>x</b>', 'group' => 'Site "B"', 'address' => '10.0.0.9'],
        5 => ['name' => 'zeta', 'group' => 'default', 'address' => '10.0.0.5'],
        4 => ['name' => 'siteb-node', 'group' => 'default', 'address' => '10.0.0.4']
    ]
);
$t->check(
    'the scope form has a Site storage nodes multi-select with no None option: "group / node" sorted by group then node, with the node id, escaped',
    1 === preg_match(
        '#<label class="form-label" for="scope-storageNodeIDs">Site storage nodes</label>'
        . '<select multiple class="form-select" name="storageNodeIDs\[\]" id="scope-storageNodeIDs">'
        . '<option value="4">default / siteb-node</option>'
        . '<option value="5">default / zeta</option>'
        . '<option value="9">Site &quot;B&quot; / &lt;b&gt;x&lt;/b&gt;</option></select>#',
        $html
    )
);
$t->check(
    'the site storage nodes help text is the decided sentence',
    false !== strpos($html, 'Clients that PXE boot from this network deploy from the least-loaded of these nodes. Leave empty to use every storage node whose address is inside this network. A node is used only when the image is assigned to its storage group and the node is online.')
);
$t->check(
    'the site storage nodes have a field for their error',
    false !== strpos($html, 'data-field="storageNodeIDs"')
);
$t->check(
    'the scope form has an IP version select with IPv4 and IPv6, and a row id for the router',
    1 === preg_match('#<select[^>]*name="family"[^>]*id="scope-family">\s*<option value="v4">IPv4</option><option value="v6">IPv6</option>#', $html)
    && false !== strpos($html, 'id="scope-router-row"')
);
$t->check('the address fields take an IPv6 address (45 characters) and the DNS list takes four (255)', 1 === preg_match('#name="network" id="scope-network" maxlength="45"#', $html) && 1 === preg_match('#name="dns" id="scope-dns" maxlength="255"#', $html));
$formSrc = methodBody($pageSrc, '_scopeModals');
$t->check(
    'every interface option says which family it can serve',
    false !== strpos($formSrc, "' data-v4=\"'") && false !== strpos($formSrc, "' data-v6=\"'")
);
$ifSrc = methodBody($pageSrc, '_scopeInterfaces');
$t->check('_scopeInterfaces() leaves out an IPv6 link-local address', false !== strpos($ifSrc, 'NetworkSettings::isLinkLocal6(') && false === strpos($ifSrc, "stripos("));
$err = new \ReflectionMethod(NetworkManagement::class, '_netScopeError');
$err->setAccessible(true);
$t->check(
    'noaddress says IPv6 for an IPv6 scope and IPv4 for an IPv4 scope',
    false !== strpos($err->invoke($page, 'noaddress', 'v6'), 'IPv6')
    && false !== strpos($err->invoke($page, 'noaddress', 'v4'), 'IPv4')
    && false !== strpos($err->invoke($page, 'noaddress'), 'IPv4')
);
$t->check(
    'notglobal is a whole sentence',
    1 === preg_match('/^An IPv6 scope needs .*are not allowed\.$/', $err->invoke($page, 'notglobal'))
);
$listSrc = methodBody($pageSrc, 'netscopes');
$t->check(
    'the list has an IP version column, and each row carries its family for the edit form',
    false !== strpos($listSrc, "_('IP version')") && false !== strpos($listSrc, "data-family=\"' . \$e(\$r['family'])")
);
$t->check(
    'the list has a Site storage nodes column after the registration profile, filled by _siteNodesCell(); each row carries its explicit ids for the edit form',
    1 === preg_match("/_\('Registration profile'\)\).*?_\('Site storage nodes'\)\).*?_\('Limited menu entries'\)/s", $listSrc)
    && false !== strpos($listSrc, "\$this->_siteNodesCell(\$r, \$nodes, \$nodeAddresses)")
    && false !== strpos($listSrc, 'NetworkScopes::addressesByNode($nodes)')
    && false !== strpos($listSrc, "data-storagenodeids=\"'")
    && false !== strpos($listSrc, "implode(',', array_map('intval', \$r['storageNodeIDs']))")
);
$cell = new \ReflectionMethod(NetworkManagement::class, '_siteNodesCell');
$cell->setAccessible(true);
// IP-literal fixtures: no DNS is used. $addr is what nodeAddresses() returns.
$siteNodes = [
    4 => ['name' => 'siteb-1', 'group' => 'default', 'address' => '172.16.2.5'],
    5 => ['name' => 'siteb-2', 'group' => 'default', 'address' => '172.16.2.6'],
    6 => ['name' => '<i>far</i>', 'group' => 'default', 'address' => '10.9.9.9'],
    7 => ['name' => 'sited', 'group' => 'default', 'address' => 'unresolved.invalid']
];
$addr = [4 => ['172.16.2.5'], 5 => ['172.16.2.6'], 6 => ['10.9.9.9'], 7 => []];
$scopeB = ['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []];
$t->check(
    'a scope with an explicit list shows those names joined by a comma, escaped, with no Automatic prefix',
    'siteb-1, &lt;i&gt;far&lt;/i&gt;' === $cell->invoke($page, ['storageNodeIDs' => [4, 6]] + $scopeB, $siteNodes, $addr)
);
$t->check(
    'a scope with no list shows Automatic and the names of the nodes inside its network',
    'Automatic: siteb-1, siteb-2' === $cell->invoke($page, $scopeB, $siteNodes, $addr)
);
$t->check(
    'a scope with no list and no node inside its network shows an em dash like the other empty cells',
    '&mdash;' === $cell->invoke($page, ['network' => '192.168.77.0'] + $scopeB, $siteNodes, $addr)
);
$t->check(
    'the import state carries storageNodes, and the script reads and posts storageNodeIDs as a list',
    false !== strpos(methodBody($pageSrc, '_profileState'), "'storageNodes' => \$storageNodes")
    && false !== strpos($js, "'regProfileID', 'storageNodeIDs'")
    && false !== strpos($js, "val(row[field] ? row[field].split(',') : [])")
    && false !== strpos($js, "$('#scope-form').serialize()")
);
$t->check('the list says dnsmasq serves direct IPv6 scopes only, when that is the engine', false !== strpos($listSrc, "'dnsmasq' === strtolower((string)(\$config['DHCP_engine']"));
$t->check(
    'the list text on router advertisements names both engines and says lifetime 0',
    false !== strpos($listSrc, 'With dnsmasq and router advertisements on, FOG advertises on')
    && false !== strpos($listSrc, 'lifetime of 0, so this server is never the default router') && false !== strpos($listSrc, 'With Kea, FOG sends no router advertisements')
    && false === strpos($listSrc, 'FOG does not send router advertisements for a scope')
);
$postSrc = methodBody($pageSrc, 'netscopesPost');
$t->check('a field error is worded for the family of the scope', false !== strpos($postSrc, "_netScopeError(\$code, (string)\$input['family'])"));
$js = $src('management/js/fog/network/fog.network.netscopes.js');
$t->check(
    'the script posts the family, hides the router and fixes the prefix at 64 for IPv6, and filters the interfaces',
    false !== strpos($js, "'family'") && false !== strpos($js, "$('#scope-router-row').toggleClass('d-none', v6)")
    && false !== strpos($js, "$('#scope-prefix').val('64')") && false !== strpos($js, "'data-v6' : 'data-v4'")
    && false !== strpos($js, "$('#scope-family').on('change', showFamily)")
);

// ---- The counts columns (#2313 phase 6) -------------------------------------
// $page was reassigned above, so read the scopes page again.
$scopesPage = methodBody($pageSrc, 'netscopes');
$t->check(
    'the table has Hosts, Leases, Pool and Tasks columns, between the menu entries and State',
    1 === preg_match(
        "/<th>' \. \\\$e\(_\('Limited menu entries'\)\).*?_\('Hosts'\).*?_\('Leases'\).*?_\('Pool'\).*?_\('Tasks'\).*?_\('State'\)/s",
        $scopesPage
    )
);
$t->check(
    'each of the three row kinds (Primary IPv4, Primary IPv6, a scope) prints the four count cells',
    3 === substr_count($scopesPage, '$this->_scopeCountCells(')
);
$t->check(
    'the counts are loaded once, before the rows, in the one pass of _scopeCounts()',
    1 === substr_count($scopesPage, '$this->_scopeCounts(')
    && strpos($scopesPage, '$this->_scopeCounts(') < strpos($scopesPage, 'id="scopePrimary"')
    && false !== strpos(methodBody($pageSrc, '_scopeCounts'), 'NetworkCounts::count(')
);
$cells = function ($name, array $args) use ($page) {
    $m = new \ReflectionMethod($page, $name);
    $m->setAccessible(true);
    return $m->invokeArgs($page, $args);
};
$t->check(
    'the cells print a percent for IPv4, a bare count for IPv6, dashes for no range and for no row',
    '<td>3</td><td>10</td><td>2 of 100 (2%)</td><td>1</td>'
        === $cells('_scopeCountCells', [['hosts' => 3, 'leases' => 10, 'tasks' => 1, 'pool' => 2, 'size' => 100, 'percent' => 2]])
    && '<td>0</td><td>4</td><td>4</td><td>0</td>'
        === $cells('_scopeCountCells', [['hosts' => 0, 'leases' => 4, 'tasks' => 0, 'pool' => 4, 'size' => null, 'percent' => null]])
    && '<td>0</td><td>0</td><td>&mdash;</td><td>0</td>'
        === $cells('_scopeCountCells', [['hosts' => 0, 'leases' => 0, 'tasks' => 0, 'pool' => null, 'size' => null, 'percent' => null]])
    && str_repeat('<td>&mdash;</td>', 4) === $cells('_scopeCountCells', [null])
);
$t->check(
    'the Primary IPv4 subnet is NetworkSettings::subnets(), the one the rest of the module uses, not a copy of its rule',
    false !== strpos($scopesPage, 'NetworkSettings::subnets(')
    && false !== strpos($scopesPage, 'NetworkCounts::primarySubnet4($subnets)')
    && false === strpos($pageSrc, '_primarySubnet(')
    && false === strpos($scopesPage, "NET_subnet_mask")
);
$t->check(
    'the Primary IPv6 range start is read with the same ?? guard as its end',
    false !== strpos($scopesPage, "(\$config['DHCP6_range_start'] ?? '') . ' - '")
);
$t->check(
    'the count loader builds no Host object per row',
    false === stripos(methodBody($pageSrc, '_scopeCounts'), 'new Host')
    && false === stripos(methodBody($pageSrc, '_scopeCounts'), 'foreach ($hosts')
);

$t->finish();
