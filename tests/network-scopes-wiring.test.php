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
// The write SQL of setEnabled(), remove() and setStates() lives in the base.
$mgrCode = (string)preg_replace(
    ['#/\*.*?\*/#s', '#//[^\n]*#'],
    '',
    $src('src/Managers/NetworkScopeManager.php')
    . $src('src/Managers/NetworkRowManager.php')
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
    && 1 === preg_match('/NetworkScopes::siteSource\(\s*\$postedNodes,/', $post)
    && false !== strpos($post, "\$errors += \$source['errors']")
    && false !== strpos($post, "'storageNodeIDs' => \$source['storageNodeIDs']")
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
            "/'netreservations' => _\('Reservations'\),\s*'netscopes' => _\('DHCP Scopes'\),\s*'nettopology' => _\('Network Topology'\),\s*'netrelay' => _\('Routing and Relay'\),\s*'netpxe' => _\('PXE Health'\),\s*'netvlans' => _\('VLANs'\),\s*'netdns' => _\('DNS Names'\),\s*'netdnsrecords' => _\('DNS Records'\),\s*'netsettings' => _\('Settings'\)/",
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

$t->check(
    'siteSave() code has_range has the decided whole-phrase message, not the fallback',
    'This scope has an address range. Its network cannot change while FOG does not hand out addresses.' === $method->invoke($page, 'has_range')
    && $fallback !== $method->invoke($page, 'has_range')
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
    ],
    false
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
    false !== strpos($html, 'Clients that PXE boot from this network deploy from the least-loaded of these nodes. Leave empty to use the storage group below, or else every storage node whose address is inside this network. A node is used only when the image is assigned to its storage group and the node is online.')
);
// ---- The storage group select (#2960) ---------------------------------------
$groupHtml = (string)$modals->invoke(
    $page,
    ['NET_interface' => 'no-such-if'],
    [],
    [],
    false,
    [7 => 'zone <b>B</b>', 3 => 'Alpha']
);
$t->check(
    'the scope form has a Site nodes from storage group select with a (none) option, then the groups by name, escaped (*)',
    1 === preg_match(
        '#<label class="form-label" for="scope-storageGroupID">Site nodes from storage group</label>'
        . '<select class="form-select" name="storageGroupID" id="scope-storageGroupID">'
        . '<option value="">\(none\)</option>'
        . '<option value="3">Alpha</option>'
        . '<option value="7">zone &lt;b&gt;B&lt;/b&gt;</option></select>#',
        $groupHtml
    )
);
$t->check(
    'the select comes right after the site storage nodes and has a field for its error and the decided help',
    1 === preg_match('#id="scope-storageNodeIDs">.*?</select><div class="invalid-feedback" data-field="storageNodeIDs"></div><div class="form-text">[^<]*</div></div><div class="mb-3"><label class="form-label" for="scope-storageGroupID">#', $groupHtml)
    && false !== strpos($groupHtml, 'data-field="storageGroupID"')
    && false !== strpos($groupHtml, 'Clients on this network use the enabled nodes of this group, read at each boot. A node you add to the group later serves this network with no change here. Leave Site storage nodes empty to use a group.')
);
$t->check(
    'the write reads storageGroupID with filter_input() and checks both sources with NetworkScopes::siteSource() (*)',
    1 === preg_match('/filter_input\(\s*INPUT_POST,\s*\'storageGroupID\',\s*FILTER_UNSAFE_RAW\s*\)/', $post)
    && 1 === preg_match('/NetworkScopes::siteSource\(\s*\$postedNodes,\s*\$postedGroup,\s*array_keys\(\$this->_storageNodes\(\)\),\s*array_keys\(\$manager->storageGroups\(\)\)\s*\)/', $post)
    && false !== strpos($post, "'storageGroupID' => \$source['storageGroupID']")
);
$t->check(
    'a group deleted since the form was read is an invalid storageGroupID, before the duplicate check (*)',
    1 === preg_match('/NetworkScopeManager::missingGroup\(\$ex\).*?\$errors\[\'storageGroupID\'\] = \'invalid\'.*?NetworkScopeManager::duplicateField\(\$ex\)/s', $post)
);
$t->check(
    'the audit text names the site group',
    1 === preg_match("/' site group '\s*\. \(null === \\\$values\['storageGroupID'\]/", $post)
);
$t->check(
    'site_source_both has its own sentence, on the scope errors',
    'Choose site storage nodes or a storage group, not both.' === $method->invoke($page, 'site_source_both')
    && false !== strpos($errorBody, "case 'site_source_both':")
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
    && 1 === preg_match('/\$this->_siteNodesCell\(\s*\$r,\s*\$nodes,\s*\$nodeAddresses,\s*\$groups\s*\)/', $listSrc)
    && false !== strpos($listSrc, 'NetworkScopes::addressesByNode($nodes)')
    && false !== strpos($listSrc, 'NetworkScopes::needsAddresses($r)')
    && false !== strpos($listSrc, "data-storagenodeids=\"'")
    && false !== strpos($listSrc, "implode(',', array_map('intval', \$r['storageNodeIDs']))")
    && false !== strpos($listSrc, "data-storagegroupid=\"'")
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
// #4182: an extra address puts a node in the network for images only.
$extraNodes = $siteNodes;
$extraNodes[4]['extra'] = ['172.16.2.55'];
$extraNodes[6] += ['extra' => ['10.8.8.8', '172.16.2.9'], 'serveHttps' => false];
$t->check(
    'a node that only an extra address puts in the network is named "(images only)", escaped; one inside by its primary address is not',
    'Automatic: siteb-1, siteb-2, &lt;i&gt;far&lt;/i&gt; (images only)' === $cell->invoke($page, $scopeB, $extraNodes, $addr)
);
$t->check(
    'a node that serves HTTPS and is inside only by an extra address is not named',
    'Automatic: siteb-1, siteb-2' === $cell->invoke($page, $scopeB, [6 => ['serveHttps' => true] + $extraNodes[6]] + $extraNodes, $addr)
);
$t->check(
    'an extra address changes nothing for a scope with an explicit list',
    'siteb-2' === $cell->invoke($page, ['storageNodeIDs' => [5]] + $scopeB, $extraNodes, $addr)
);
$groupScope = ['storageGroupID' => 3, 'storageGroupNodeIDs' => [6, 4, 99]] + $scopeB;
$t->check(
    'a group scope shows Storage group NAME: and the names of its enabled nodes, escaped, and resolves no address (*)',
    'Storage group Site &lt;A&gt;: siteb-1, &lt;i&gt;far&lt;/i&gt;' === $cell->invoke($page, $groupScope, $siteNodes, [], [3 => 'Site <A>'])
);
$t->check(
    'a group with no enabled node says so, and does not show the network nodes (*)',
    'Storage group Empty: no enabled nodes' === $cell->invoke($page, ['storageGroupNodeIDs' => []] + $groupScope, $siteNodes, $addr, [3 => 'Empty'])
);
$t->check(
    'an explicit list beats the group in the cell',
    'siteb-2' === $cell->invoke($page, ['storageNodeIDs' => [5]] + $groupScope, $siteNodes, [], [3 => 'x'])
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
    false !== strpos($js, "'family'")
    && false !== strpos($html, 'id="scope-router-row" data-show-when=\'{"scope-family":["v4"]}\'')
    && false !== strpos($js, "$('#scope-prefix').val(none ? '' : '64')") && false !== strpos($js, "'data-v6' : 'data-v4'")
    && false !== strpos($js, "$('#scope-family').on('change', showFamily)")
);
$t->check(
    'the interface row shows for the Direct kind only',
    false !== strpos($html, 'id="scope-interface-row" data-show-when=\'{"scope-kind":["direct"]}\'')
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

// ---- Site-only scopes: a server that does not manage DHCP ----------------
// The gate is split in two. A hard block (no settings, not the master node)
// keeps the page read-only. "Hands out no addresses" is NOT a block: it
// makes the page save site-only scopes.
$gate = methodBody($pageSrc, '_scopesDisabled');
$t->check(
    'the hard block names no settings file and no master node check besides its own two, and never reads NetworkScopes::unavailable() or the DHCP-managed test',
    false !== strpos($gate, '[] === $config')
    && false !== strpos($gate, '$this->_netIsMasterNode()')
    && false === strpos($gate, 'NetworkScopes::unavailable')
    && false === strpos($gate, '_netSettingsDisabled')
    && false === strpos($gate, 'NetworkSettings::unavailable')
);
$gateCall = function ($name, array $config) use ($page) {
    $m = new \ReflectionMethod($page, $name);
    $m->setAccessible(true);
    return $m->invoke($page, $config);
};
$t->check(
    'no network settings is a hard block with a sentence',
    '' !== $gateCall('_scopesDisabled', [])
);
$managed = ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_proxy' => ''];
$t->check(
    'DHCP not managed, an unknown engine and dnsmasq proxy mode are site-only reasons, each with a sentence',
    '' !== $gateCall('_scopesSiteReason', ['DHCP_enabled' => 'no'])
    && '' !== $gateCall('_scopesSiteReason', ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'nope'])
    && '' !== $gateCall('_scopesSiteReason', ['DHCP_proxy' => 'yes'] + $managed)
);
$t->check(
    'a server that manages DHCP has no site-only reason',
    '' === $gateCall('_scopesSiteReason', $managed)
);
$siteHtml = (string)$modals->invoke($page, ['NET_interface' => 'no-such-if'], [], [], true);
$t->check(
    'the site-only form has the name, description, IP version, VLAN, network, prefix, registration profile, site storage nodes and storage group fields (*)',
    9 === preg_match_all(
        '#name="(name|description|family|vlan|network|prefix|regProfileID|storageNodeIDs\[\]|storageGroupID)"#',
        $siteHtml
    )
);
$hidden = [];
foreach (['kind', 'interface', 'rangeStart', 'rangeEnd', 'router', 'dns', 'leaseTime'] as $f) {
    if (false !== strpos($siteHtml, 'name="' . $f . '"') || false !== strpos($siteHtml, 'id="scope-' . $f . '"')) {
        $hidden[] = $f;
    }
}
$t->check(
    'the site-only form has no kind, interface, range, router, DNS or lease time field'
    . ([] === $hidden ? '' : ' (shown: ' . implode(', ', $hidden) . ')'),
    [] === $hidden
);
$shown = [];
foreach (['kind', 'interface', 'rangeStart', 'rangeEnd', 'router', 'dns', 'leaseTime'] as $f) {
    if (false === strpos($html, 'name="' . $f . '"')) {
        $shown[] = $f;
    }
}
$t->check(
    'the managed form still has all seven DHCP fields'
    . ([] === $shown ? '' : ' (missing: ' . implode(', ', $shown) . ')'),
    [] === $shown
);
$t->check(
    'the page offers no Enable or Disable button in site-only mode, and prints Site only and a dash for the range of a row with no range',
    1 === preg_match('/if \(!\$siteOnly\) \{\s*\$actions \.= [^;]*scope-toggle/s', $scopesPage)
    && false !== strpos($scopesPage, "\$state = \$e(_('Site only'));")
    && 1 === preg_match("/\\\$noRange\s*\?\s*'&mdash;'\s*:\s*\\\$e\(\\\$r\['rangeStart'\]/", $scopesPage)
);
$t->check(
    'the page shows the one-sentence intro in site-only mode, and a hard block still shows its alert',
    false !== strpos($scopesPage, "_('FOG does not hand out addresses on this server. A scope here '")
    && false !== strpos($scopesPage, "'names a site: its subnet, its storage nodes and its '")
    && false !== strpos($scopesPage, "'registration profile.')")
    && false !== strpos($scopesPage, '$body .= $siteOnly ? $intro :')
    && false !== strpos($scopesPage, "alert alert-warning")
    && false !== strpos($scopesPage, "\$siteOnly = '' === \$reason")
);
$t->check(
    'the buttons still need settings.edit and no hard block, and the form gets the site-only flag',
    false !== strpos($scopesPage, "Authorization::can('settings.edit') && '' === \$reason")
    && 1 === preg_match('/\$this->_scopeModals\(\s*\$config,\s*\$profiles,\s*\$nodes,\s*\$siteOnly,\s*\$groups\s*\)/', $scopesPage)
);
$t->check(
    'the write refuses action=toggle in site-only mode with the site-only reason, before it reads the row',
    1 === preg_match(
        "/if \(\\\$siteOnly && 'toggle' === \\\$action\) \{\s*\\\$this->_jsonExit\(\s*HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,\s*\['error' => \\\$siteReason/",
        $post
    )
    && strpos($post, "'toggle' === \$action") < strpos($post, '$manager->find($id)')
);
$t->check(
    'the write refuses to enable a scope with no range, with the decided sentence, before it enables',
    1 === preg_match(
        "/if \(\\\$enable && NetworkScopes::isSiteOnly\(\\\$row\)\) \{.*?Add an address range before you enable '\s*\.\s*'this scope\./s",
        $post
    )
    && strpos($post, 'NetworkScopes::isSiteOnly($row)') < strpos($post, '$manager->setEnabled($id, $enable)')
);
$t->check(
    'the write in site-only mode reads only the site fields, saves with siteSave() (validateSite(), the range lock, the stored DHCP data of an edit), and stores a new scope disabled',
    1 === preg_match('/\$fields = \$siteOnly\s*\?\s*NetworkScopes::SITE_FIELDS\s*:\s*NetworkScopes::FIELDS;/', $post)
    && false !== strpos($post, 'NetworkScopes::siteSave($input, $others, $stored)')
    && false === strpos($post, 'NetworkScopes::validateSite(')
    && false !== strpos($post, '$asSite = $siteOnly || NetworkScopes::asksNoNetwork($input);')
    && 1 === preg_match("/if \(\\\$asSite && 'add' === \\\$action\) \{\s*\\\$values\['enabled'\] = false;/", $post)
);
$t->check(
    'the import state tells the profile planner whether this server is site-only',
    false !== strpos(methodBody($pageSrc, '_profileState'), "\$state['siteOnly'] = '' !== \$this->_scopesSiteReason(\$config)")
    && false !== strpos(methodBody($pageSrc, '_profileState'), "'scopes' => \$this->_scopesDisabled(\$config)")
);
$t->check(
    'the manager stores a new row disabled when its values say so, and enabled when they say nothing',
    false !== strpos($mgrCode, "(\$values['enabled'] ?? true) ? 1 : 0")
    && false !== strpos($mgrCode, '`nsCreatedAt`,`nsEnabled`)')
);

$t->finish();
