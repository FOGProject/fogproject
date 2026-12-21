<?php
/**
 * License, API Tokens and Webhooks are nodes of their own, wired end to end.
 *
 * They used to be subs of the About page (`?node=about&sub=...`). A node move
 * is several edits in several files, and getting most of them right yields a
 * page that looks moved and does not work. Each check below is one of those
 * edits, for each of the three nodes:
 *
 *   - the page class exists, is namespaced and answers for the node, and its
 *     entry point is index(...$args) so render() loads fog.<node>.list.js;
 *   - the class is in BOTH composer classmaps (entrypoint-classes-resolve
 *     covers the whole tree, this pins the three by name);
 *   - the permission alias is the one the parity test proves;
 *   - the menu has a node entry, the right section and, for the API pair, the
 *     API group; License is a Resources node;
 *   - the entry is gone from BOTH copies of the About sub-menu list, and the
 *     page leaves no method of its old name behind on FOGConfigurationPage
 *     except a redirect to the new node;
 *   - the JS sits where Page.php derives it from the node, and no copy is left
 *     under about/, where nothing would load it;
 *   - FINDING B: no node is named so that FOGPage's ucfirst(node).'Manager'
 *     finds a real manager. `apitoken` would find APITokenManager and hand the
 *     generic deletemulti/export/import subs a path onto the apiTokens table.
 *
 * DB-free. Boots through FogTestHarness with a fake DB, to ask qualify().
 *
 * Usage: php tests/about-split-nodes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('about-split-nodes');
FogTestHarness::fakeDb();

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web/';
$read = function ($rel) use ($web) {
    return is_file($web . $rel) ? (string)file_get_contents($web . $rel) : '';
};

// node => [class, alias target, label, JS file or null]
$nodes = [
    'license' => ['LicensePage', 'settings', 'License', null],
    'apitokens' => [
        'ApiTokenManagement',
        'apitoken',
        'API Tokens',
        'apitokens/fog.apitokens.list.js',
    ],
    'webhooks' => [
        'WebhookManagement',
        'webhook',
        'Webhooks',
        'webhooks/fog.webhooks.list.js',
    ],
];

$auth = $read('src/Auth/Authorization.php');
$fogpage = $read('src/Base/FOGPage.php');
$hook = $read('src/Hooks/SubMenuData.php');
$conf = $read('src/Pages/FOGConfigurationPage.php');
$map = $read('vendor/composer/autoload_classmap.php');
$static = $read('vendor/composer/autoload_static.php');

$about = [];
foreach (['live' => $fogpage, 'dead' => $hook] as $copy => $src) {
    $about[$copy] = preg_match("/case 'about':(.*?)case 'network':/s", $src, $m)
        ? $m[1]
        : '';
    $t->check("the $copy About sub-menu list was found", '' !== $about[$copy]);
}
// The About page keeps its own node-alias to settings, for the comparison.
$t->check(
    'about still resolves through settings',
    (bool)preg_match("/'about'\s*=>\s*'settings'/", $auth)
);

foreach ($nodes as $node => $spec) {
    list($class, $alias, $label, $js) = $spec;
    $src = $read("src/Pages/$class.php");

    $t->check("$node: src/Pages/$class.php exists", '' !== $src);
    $t->check(
        "$node: it declares $class extends FOGPage",
        (bool)preg_match("#class\s+$class\s+extends\s+FOGPage#", $src)
    );
    $t->check(
        "$node: it answers for node \"$node\"",
        (bool)preg_match("#public\s+\\\$node\s*=\s*'$node'#", $src)
    );
    $t->check(
        "$node: it is declared under FOG\\Pages",
        (bool)preg_match('#^namespace\s+FOG\\\\Pages;#m', $src)
    );
    $t->check(
        "$node: its entry point is index(...\$args)",
        (bool)preg_match('#public\s+function\s+index\(\.\.\.\$args\)#', $src)
    );
    $t->check(
        "$node: $class is in both composer classmaps",
        false !== strpos($map, "'FOG\\\\Pages\\\\$class' =>")
        && false !== strpos($static, "'FOG\\\\Pages\\\\$class' =>")
    );

    // The gate does not move.
    $t->check(
        "$node: NODE_ALIASES maps it onto $alias",
        (bool)preg_match("/'$node'\s*=>\s*'$alias'/", $auth)
    );

    // Menu: a node entry with its label.
    $t->check(
        "$node: the menu has a node entry labeled $label",
        (bool)preg_match("/'$node'\s*=>\s*\[\s*_\('$label'\)/", $fogpage)
    );
    // No default list/add pair for a page.
    $t->check(
        "$node: it is in the no-sub-menu group of _buildSubMenuItems()",
        (bool)preg_match(
            "/case 'apidocs':.*?case '$node':.*?\\\$menu = \[\];/s",
            $fogpage
        )
    );
    // Gone from both About lists.
    foreach ($about as $copy => $list) {
        $t->check(
            "$node: gone from the $copy About sub-menu list",
            '' !== $list && false === strpos($list, "'$node'")
        );
    }

    // The old URL: a redirect, and only a redirect.
    $t->check(
        "$node: the old ?node=about&sub=$node URL redirects",
        (bool)preg_match(
            "#public function $node\(\)\s*\{\s*self::redirect\('\?node=$node'\);#",
            $conf
        )
    );

    // JS where Page.php looks, and not where it used to be.
    if (null !== $js) {
        $t->check(
            "$node: the JS is at js/fog/$js, which Page.php derives",
            is_file($web . "management/js/fog/$js")
        );
        $old = "management/js/fog/about/fog.about.$node.js";
        $t->check(
            "$node: and no copy is left at $old",
            !is_file($web . $old)
        );
        $jsSrc = $read("management/js/fog/$js");
        $t->check(
            "$node: the script hardcodes no ?node=about&sub=",
            '' !== $jsSrc && false === strpos($jsSrc, 'node=about')
        );
    }

    // FINDING B. ucfirst(node) is FOGPage's childClass; the manager it would
    // build is ucfirst(node).'Manager'. Neither may resolve to a real class.
    foreach ([ucfirst($node) . 'Manager', ucfirst($node)] as $cls) {
        $t->check(
            "$node: $cls resolves to no real class (Finding B)",
            $cls === \FOG\Base\FOGBase::qualify($cls)
        );
    }
}

// License is the one node in Resources; the API pair share a group with
// API Documentation and no other.
$t->check(
    'RESOURCE_NODES is [license]',
    (bool)preg_match("/const RESOURCE_NODES = \['license'\];/", $fogpage)
);
$t->check(
    'the API group lists apidocs, apitokens and webhooks, in order',
    (bool)preg_match(
        "/'api'\s*=>\s*\[.*?'children'\s*=>\s*\['apidocs', 'apitokens', 'webhooks'\]/s",
        $fogpage
    )
);
$t->check(
    'Administration lists the API nodes after about',
    (bool)preg_match(
        "/'about', 'apidocs', 'apitokens', 'webhooks', 'user'/",
        $fogpage
    )
);

// The shared helpers moved up to FOGPage, and FOGConfigurationPage no longer
// declares private copies (which would shadow, and hide the move).
foreach (['_postOnlyRefusal', 'postedRemItems'] as $fn) {
    $t->check(
        "$fn is declared on FOGPage",
        (bool)preg_match("/(protected|public) (static )?function $fn\(/", $fogpage)
    );
}
$t->check(
    'FOGConfigurationPage keeps no private copy of either helper',
    !preg_match('/function (_postOnly|_postOnlyRefusal|_postedRemItems|postedRemItems)\(/', $conf)
);

// ---------------------------------------------------------------------------
// The Boot group: Kernels & Inits, Secure Boot and Boot PINs.
//
// node => [class, alias target, label, JS files, old JS names, the stubs left
// on FOGConfigurationPage => where each redirects, About list keys that left,
// whether the node is in the no-sub-menu group of _buildSubMenuItems()].
// ---------------------------------------------------------------------------
$boot = [
    'kernels' => [
        'KernelManagement',
        'settings',
        'Kernels & Inits',
        ['kernels/fog.kernels.kernel.js', 'kernels/fog.kernels.initrd.js'],
        ['fog.about.kernel.js', 'fog.about.initrd.js'],
        ['kernel' => '?node=kernels&sub=kernel', 'initrd' => '?node=kernels&sub=initrd'],
        ['kernel', 'initrd'],
        false,
    ],
    'secureboot' => [
        'SecureBootPage',
        'settings',
        'Secure Boot',
        [],
        [],
        ['secureBoot' => '?node=secureboot'],
        ['secureBoot'],
        true,
    ],
    'bootpins' => [
        'BootPinManagement',
        'bootpin',
        'Boot PINs',
        ['bootpins/fog.bootpins.list.js'],
        ['fog.about.bootpins.js'],
        ['bootpins' => '?node=bootpins'],
        ['bootpins'],
        true,
    ],
];
foreach ($boot as $node => $spec) {
    list($class, $alias, $label, $jsFiles, $oldJs, $stubs, $aboutKeys, $noSub) = $spec;
    $src = $read("src/Pages/$class.php");

    $t->check("$node: src/Pages/$class.php exists", '' !== $src);
    $t->check(
        "$node: it declares $class extends FOGPage",
        (bool)preg_match("#class\s+$class\s+extends\s+FOGPage#", $src)
    );
    $t->check(
        "$node: it answers for node \"$node\"",
        (bool)preg_match("#public\s+\\\$node\s*=\s*'$node'#", $src)
    );
    $t->check(
        "$node: it is declared under FOG\\Pages",
        (bool)preg_match('#^namespace\s+FOG\\\\Pages;#m', $src)
    );
    $t->check(
        "$node: its entry point is index(...\$args)",
        (bool)preg_match('#public\s+function\s+index\(\.\.\.\$args\)#', $src)
    );
    $t->check(
        "$node: $class is in both composer classmaps",
        false !== strpos($map, "'FOG\\\\Pages\\\\$class' =>")
        && false !== strpos($static, "'FOG\\\\Pages\\\\$class' =>")
    );
    $t->check(
        "$node: NODE_ALIASES maps it onto $alias",
        (bool)preg_match("/'$node'\s*=>\s*'$alias'/", $auth)
    );
    $t->check(
        "$node: the menu has a node entry labeled $label",
        (bool)preg_match("/'$node'\s*=>\s*\[\s*_\('" . preg_quote($label, '/') . "'\)/", $fogpage)
    );
    if ($noSub) {
        $t->check(
            "$node: it is in the no-sub-menu group of _buildSubMenuItems()",
            (bool)preg_match(
                "/case 'apidocs':.*?case '$node':.*?\\\$menu = \[\];/s",
                $fogpage
            )
        );
    } else {
        $t->check(
            "$node: it has a sub-menu case of its own, before about",
            (bool)preg_match("/case '$node':\s*\\\$menu = \[.*?case 'about':/s", $fogpage)
        );
    }
    foreach ($about as $copy => $list) {
        foreach ($aboutKeys as $key) {
            $t->check(
                "$node: '$key' is gone from the $copy About sub-menu list",
                '' !== $list && false === strpos($list, "'$key'")
            );
        }
    }
    foreach ($stubs as $stub => $target) {
        $t->check(
            "$node: the old ?node=about&sub=$stub URL redirects to $target",
            (bool)preg_match(
                "#public function $stub\(\)\s*\{\s*self::redirect\('"
                . preg_quote($target, '#') . "'\);#",
                $conf
            )
        );
    }
    foreach ($jsFiles as $js) {
        $t->check("$node: the JS is at js/fog/$js", is_file($web . "management/js/fog/$js"));
        $jsSrc = $read("management/js/fog/$js");
        $t->check(
            "$node: $js hardcodes no ?node=about&sub=",
            '' !== $jsSrc && false === strpos($jsSrc, 'node=about')
        );
    }
    foreach ($oldJs as $old) {
        $t->check(
            "$node: no copy is left at js/fog/about/$old",
            !is_file($web . "management/js/fog/about/$old")
        );
    }
    foreach ([ucfirst($node) . 'Manager', ucfirst($node)] as $cls) {
        $t->check(
            "$node: $cls resolves to no real class (Finding B)",
            $cls === \FOG\Base\FOGBase::qualify($cls)
        );
    }
}
// kernels lands on its Kernel Update page, because the node has no list.js.
$t->check(
    'kernels: index() redirects to the kernel sub, which has a script of its own',
    (bool)preg_match(
        "#function index\(\.\.\.\\\$args\)\s*\{\s*self::redirect\('\?node=kernels&sub=kernel'\);#",
        $read('src/Pages/KernelManagement.php')
    )
);
$t->check(
    'secureboot: index() renders secureBoot(), which stays public for the old sub name',
    (bool)preg_match(
        '#function index\(\.\.\.\$args\)\s*\{\s*\$this->secureBoot\(\);#',
        $read('src/Pages/SecureBootPage.php')
    )
    && (bool)preg_match('#public function secureBoot\(\)#', $read('src/Pages/SecureBootPage.php'))
);
// The three nodes sit with iPXE and WinPE in the Boot group, in Imaging.
$t->check(
    'the Boot group lists ipxe, winpe, kernels, secureboot and bootpins, in order',
    (bool)preg_match(
        "/'boot'\s*=>\s*\[.*?'children'\s*=>\s*\[\s*'ipxe', 'winpe', 'kernels', 'secureboot', 'bootpins',?\s*\]/s",
        $fogpage
    )
);
$t->check(
    'Imaging lists the three nodes after winpe',
    (bool)preg_match("/'ipxe', 'winpe',\s*'kernels', 'secureboot', 'bootpins',/", $fogpage)
);
// Boot PINs keeps its default page on task.task.
$t->check(
    "SUB_OVERRIDES['bootpin'] keeps '' and 'list' on task.task",
    (bool)preg_match(
        "/'bootpin'\s*=>\s*\[\s*'' => 'task\.task',\s*'list' => 'task\.task'\s*\]/",
        $auth
    )
);
// Deleted Menu Items is a sub of the ipxe node, not a node.
$t->check(
    'Deleted Menu Items: the ipxe sub-menu offers recentlydeleted',
    false !== strpos($fogpage, "\$menu['recentlydeleted'] = _('Deleted Menu Items');")
);
$t->check(
    'Deleted Menu Items: no settings.view filter was added for it',
    false === strpos($fogpage, "unset(\$menu['recentlydeleted'])")
);
$t->check(
    'Deleted Menu Items: IpxeManagement has the page and its list, restore and purge subs',
    (bool)preg_match(
        '#function recentlydeleted\(\).*function recentlydeletedlist\(\).*function recentlydeletedrestore\(\).*function recentlydeletedpurge\(\)#s',
        $read('src/Pages/IpxeManagement.php')
    )
);
$t->check(
    'Deleted Menu Items: the script is at js/fog/ipxe/fog.ipxe.recentlydeleted.js, none left under about',
    is_file($web . 'management/js/fog/ipxe/fog.ipxe.recentlydeleted.js')
    && !is_file($web . 'management/js/fog/about/fog.about.recentlydeleted.js')
);
$rdJs = $read('management/js/fog/ipxe/fog.ipxe.recentlydeleted.js');
$t->check(
    'Deleted Menu Items: the script hardcodes no ?node=about&sub=',
    '' !== $rdJs && false === strpos($rdJs, 'node=about')
);
$t->check(
    'Deleted Menu Items: the old ?node=about&sub=recentlydeleted URL redirects',
    (bool)preg_match(
        "#public function recentlydeleted\(\)\s*\{\s*self::redirect\('\?node=ipxe&sub=recentlydeleted'\);#",
        $conf
    )
);
foreach ($about as $copy => $list) {
    $t->check(
        "Deleted Menu Items: 'recentlydeleted' is gone from the $copy About sub-menu list",
        '' !== $list && false === strpos($list, "'recentlydeleted'")
    );
}
// Nothing else of the moved pages is left behind on FOGConfigurationPage.
$left = [];
foreach ([
    'kernelPost', 'initrdPost', 'bootfilekeep', 'bootfiledefault', 'bootfiledelete',
    'bootfilekeepPost', 'bootfiledefaultPost', 'bootfiledeletePost',
    '_bootFileNamed', '_defaultKeysFor', '_defaultPointers', '_bootFileTable',
    '_bootFileActions', '_downloadView', '_downloadPost',
    'bootpinlist', 'bootpinrevoke', 'bootpinreveal', 'bootpinlistPost',
    'bootpinrevokePost', 'bootpinrevealPost',
    'recentlydeletedlist', 'recentlydeletedrestore', 'recentlydeletedpurge',
    'recentlydeletedlistPost', 'recentlydeletedrestorePost', 'recentlydeletedpurgePost',
] as $fn) {
    if (preg_match("/function $fn\(/", $conf)) {
        $left[] = $fn;
    }
}
$t->check(
    'FOGConfigurationPage keeps none of the moved handlers: ' . (count($left) ? implode(', ', $left) : 'none'),
    count($left) < 1
);
// Where the other two callers post.
$t->check(
    'the boot file actions in fog.common.js post to node=kernels',
    false !== strpos($read('management/js/fog/fog.common.js'), "'?node=kernels&sub=' + sub")
);
$t->check(
    'the REST download value points at node=kernels',
    false !== strpos(fogRouteSource(), 'index.php?node=kernels&sub=$type')
    && false === strpos(fogRouteSource(), 'index.php?node=about&sub=$type')
);

$t->finish();
