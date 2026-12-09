<?php
/**
 * The Network pages are a node of their own, with their gate unmoved.
 *
 * Network Services, DHCP Leases, Reservations and Network
 * Settings used to be tabs on the FOG Configuration page --
 * `?node=about&sub=netservices` and friends. They now sit in the sidebar
 * under Network. Same shape as the log viewer move
 * (tests/logviewer-is-its-own-node.test.php), plus two checks that move did
 * not need: the registry's only `network` node is the VLAN permission, and
 * four old URLs redirect, not one. Each item below is one group of assertions:
 *
 *   - the page class exists, is namespaced, and answers for the node, or
 *     FOGPageManager finds nothing and the node 404s;
 *   - the permission alias is present, matches `about`'s, and the registry
 *     has no `network` action but `vlan` (#2313) -- any other would be a new
 *     grantable permission, which is an access change and not part of a move;
 *   - the sidebar lists it, and the About sub-menu no longer carries the
 *     three subs, in BOTH copies (FOGPage runs; SubMenuData::subMenu() never
 *     runs, but is kept in step on purpose);
 *   - the old `?node=about&sub=net...` URLs still redirect;
 *   - the JS sits where Page.php will look for it. This is the one that
 *     fails silently: the page renders, the grid is empty, nothing logs.
 *
 * Static: this reads the source, so it needs no database and no web server.
 *
 * Usage: php tests/network-is-its-own-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$repo = dirname(__DIR__);
$web = $repo . '/packages/web/';

// [passed, what it means], classified in one pass at the end.
$results = [];

$page = $web . 'src/Pages/NetworkManagement.php';
$src = is_file($page) ? (string)file_get_contents($page) : '';

$results[] = [
    '' !== $src,
    'the page file exists at src/Pages/NetworkManagement.php',
];
$results[] = [
    (bool)preg_match('#class\s+NetworkManagement\s+extends\s+FOGPage#', $src),
    'it declares NetworkManagement, the class its filename promises',
];
$results[] = [
    (bool)preg_match('#public\s+\$node\s*=\s*\'network\'#', $src),
    'and answers for node "network"',
];
// FOGPageManager::loadPageClasses() derives FOG\Pages\NetworkManagement
// straight from the file path and checks class_exists() against THAT name.
$results[] = [
    (bool)preg_match('#^namespace\s+FOG\\\\Pages;#m', $src),
    'and is declared under FOG\\Pages, the namespace loadPageClasses() '
        . 'resolves it by',
];
$results[] = [
    (bool)preg_match('#public\s+function\s+index\(\.\.\.\$args\)#', $src),
    'and its entry point is index(...$args), matching FOGPage',
];
$results[] = [
    (bool)preg_match(
        '#function\s+index\(\.\.\.\$args\)\s*\{\s*self::redirect\(\'\?node=network&sub=netoverview\'\);#',
        $src
    ),
    'and index() redirects to ?node=network&sub=netoverview',
];
// The sub names are what Authorization resolves the permission from, so
// they must not change in a move.
foreach (['netservices', 'netleases', 'netreservations', 'getnetleases', 'netsettings'] as $sub) {
    $results[] = [
        (bool)preg_match('#public\s+function\s+' . $sub . '\(\)#', $src),
        "the sub $sub keeps its name on the new page",
    ];
}

// THE GATE MUST NOT MOVE. Relocating a page in the sidebar is not an
// access-control decision, so network maps onto whatever `about` maps onto.
$auth = (string)file_get_contents($web . 'src/Auth/Authorization.php');
preg_match('#\'about\'\s*=>\s*\'(\w+)\'#', $auth, $aboutNode);
preg_match('#\'network\'\s*=>\s*\'(\w+)\'#', $auth, $netNode);
$results[] = [
    !empty($netNode[1]),
    'network has a NODE_ALIASES entry, so it is not silently unguarded',
];
$results[] = [
    !empty($aboutNode[1]) && ($netNode[1] ?? null) === $aboutNode[1],
    'and it resolves to the same node as about ('
        . ($aboutNode[1] ?? '?') . '), so nobody gained or lost access',
];
// coreRegistry() holds the grantable permission nodes. The move to its own
// node grants nothing of its own: the pages still gate on `about`'s
// permission. The one `network` node there is the VLAN permission of #2313
// (network.vlan, pinned by tests/network-vlan-permission.test.php) and the
// DNS Names write of #2313 (network.dns, pinned by
// tests/network-dns-permission.test.php), and the lease import route
// (network.leaseimport, forum 18347), and it has no other action. A view
// or edit action under `network` would be a new way into the pages that this
// move did not intend.
preg_match('#function\s+coreRegistry\(\)\s*\{(.*?)\n    \}\n#s', $auth, $registry);
preg_match('#\'network\'\s*=>\s*\[([^\]]*)\]#', $registry[1] ?? '', $netActions);
$results[] = [
    !empty($registry[1]) && isset($netActions[1]) && "'vlan', 'dns', 'leaseimport'" === trim($netActions[1]),
    "and network is a key of coreRegistry() with only the actions 'vlan', 'dns' and 'leaseimport', so the move gave the pages no permission of their own",
];

$fogpage = (string)file_get_contents($web . 'src/Base/FOGPage.php');
$submenu = (string)file_get_contents($web . 'src/Hooks/SubMenuData.php');

$results[] = [
    (bool)preg_match("#'network'\s*=>\s*\[\s*_\('Network'\)#", $fogpage),
    'the sidebar has a top-level Network entry',
];
$results[] = [
    (bool)preg_match(
        "#'network'\s*=>\s*\[[^\]]*\],\s*'about'\s*=>\s*\[#",
        $fogpage
    ),
    'and it sits immediately before FOG Configuration',
];

// The three subs are gone from the About sub-menu, in both copies, and
// present under the network case.
foreach (['src/Base/FOGPage.php' => $fogpage, 'src/Hooks/SubMenuData.php' => $submenu] as $file => $text) {
    preg_match("#case 'about':(.*?)case 'network':(.*?)case 'plugin':#s", $text, $m);
    $about = $m[1] ?? '';
    $network = $m[2] ?? '';
    $results[] = [
        '' !== $about && '' !== $network,
        "$file has an about case followed by a network case",
    ];
    $results[] = [
        false === strpos($about, "'netservices'")
            && false === strpos($about, "'netleases'")
            && false === strpos($about, "'netsettings'"),
        "$file: the About sub-menu no longer lists the three network subs",
    ];
    $results[] = [
        (bool)preg_match(
            "#'netservices'\s*=>\s*_\('Services'\),\s*'netleases'\s*=>\s*_\('DHCP Leases'\),\s*'netreservations'\s*=>\s*_\('Reservations'\),\s*'netscopes'\s*=>\s*_\('DHCP Scopes'\),\s*'nettopology'\s*=>\s*_\('Network Topology'\),\s*'netrelay'\s*=>\s*_\('Routing and Relay'\),\s*'netpxe'\s*=>\s*_\('PXE Health'\),\s*'netvlans'\s*=>\s*_\('VLANs'\),\s*'netdns'\s*=>\s*_\('DNS Names'\),\s*'netdnsrecords'\s*=>\s*_\('DNS Records'\),\s*'netsettings'\s*=>\s*_\('Settings'\)#",
            $network
        ),
        "$file: the Network sub-menu lists Services, DHCP Leases, Reservations, DHCP Scopes, Network Topology, Routing and Relay, VLANs, DNS Names and Settings",
    ];
}

// The old URLs still resolve. They are in bookmarks and in the fog-docs
// pages, so each redirects rather than 404ing.
$conf = (string)file_get_contents(
    $web . 'src/Pages/FOGConfigurationPage.php'
);
$stubs = [
    'netservices' => 'netservices',
    'netleases' => 'netleases',
    'netsettings' => 'netsettings',
    // Reservations are their own page.
    'netreservations' => 'netreservations',
];
foreach ($stubs as $old => $new) {
    $results[] = [
        (bool)preg_match(
            '#function\s+' . $old . '\(\)\s*\{\s*self::redirect\(\'\?node=network&sub=' . $new . '\'\);#',
            $conf
        ),
        "the old ?node=about&sub=$old URL redirects to ?node=network&sub=$new",
    ];
}

// Page.php builds the script path as js/fog/{node}/fog.{node}.{sub}.js.
$results[] = [
    is_file($web . 'management/js/fog/network/fog.network.netleases.js'),
    'the JS is at the path Page.php derives from the node name',
];
$results[] = [
    !is_file($web . 'management/js/fog/about/fog.about.netleases.js'),
    'and is no longer at its old about/ path, where nothing would load it',
];
// disableFormDefaults() blocks every form's own submit. Without its page
// script, the Settings form's Save button posts nothing.
$settingsJs = $web . 'management/js/fog/network/fog.network.netsettings.js';
$results[] = [
    is_file($settingsJs)
        && false !== strpos(
            (string)file_get_contents($settingsJs),
            "\$('#netsettings-form').on('submit'"
        ),
    'the Settings page script submits #netsettings-form',
];
$results[] = [
    false !== strpos($src, '<form id="netsettings-form"'),
    'and the Settings form carries that id',
];

$failed = 0;
foreach ($results as [$passed, $why]) {
    echo $passed ? "  ok    $why\n" : "  FAIL  $why\n";
    $failed += $passed ? 0 : 1;
}
echo "\n";
if ($failed > 0) {
    echo 'FAIL (' . $failed . ' of ' . count($results) . " assertions)\n";
    exit(1);
}
echo 'PASS (' . count($results) . " assertions)\n";
