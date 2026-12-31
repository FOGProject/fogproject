<?php
/**
 * The Pending Hosts delete modal tells the truth about Recently Deleted
 * (#3298).
 *
 * A deleted pending host is archived to Recently Deleted (#3158), so the
 * modal of HostManagement::pending() must use the wording FOGPage uses for
 * the other types the bin takes (#3296), not "This cannot be undone.".
 * Renders the real page method and reads the HTML it echoes.
 *
 * Usage: php tests/host-pending-delete-modal.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('host-pending-delete-modal');
FogTestHarness::fakeDb();

$t = new FogChecks();

$page = new \FOG\Pages\HostManagement();
// The shared grid modal in FOGPage::render() reads the node; pin it to host.
$page->node = 'host';
ob_start();
try {
    $page->pending();
} finally {
    $html = ob_get_clean();
}

// The page echoes its own modal inside the card footer. FOGPage::render()
// adds a shared grid modal before it, which reads the bin's type list and so
// is not what this test is about.
$pos = strrpos((string)$html, '<div class="card-footer">');
$footer = false === $pos ? '' : substr((string)$html, $pos);

$t->check(
    'the pending page renders its own delete modal in the card footer',
    false !== strpos($footer, 'id="deleteModal"')
);
$t->check(
    'the pending delete modal says the hosts go to Recently Deleted',
    false !== strpos(
        $footer,
        'The selected items go to Recently Deleted. You can restore them from there.'
    )
);
$t->check(
    'the pending delete modal no longer says "This cannot be undone."',
    false === strpos($footer, 'This cannot be undone.')
);

// A deleted iPXE menu item goes to Deleted Menu Items, so the shared modal of
// its list must say so, and its button must not count "ipxes" (#4518).
// The shared modal is drawn only for a user who may delete.
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'admin');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$node = 'ipxe';
$sub = 'list';
$html = (string)(new \FOG\Pages\IpxeManagement())->process();
$t->check(
    'the menu item list renders the shared delete modal',
    false !== strpos($html, 'id="deleteModal"')
);
$t->check(
    'the menu item delete modal says the items go to Deleted Menu Items',
    false !== strpos(
        $html,
        'The selected items go to Deleted Menu Items. You can restore them from there.'
    )
);
$t->check(
    'the menu item delete modal does not say "This cannot be undone."',
    false === strpos($html, 'This cannot be undone.')
);

// The confirm button adds "s" to the node name unless the list gives a noun.
// That reads well only for the lists named here. The last three have no such
// button: syncpath has no Delete selected, and the pending pages say "Delete".
$plain = [
    'fog.bundle.list.js', 'fog.group.list.js', 'fog.host.list.js',
    'fog.image.list.js', 'fog.printer.list.js', 'fog.role.list.js',
    'fog.site.list.js', 'fog.snapin.list.js', 'fog.user.list.js',
    'fog.syncpath.list.js', 'fog.host.pending.js', 'fog.host.pendingMacs.js'
];
$unnamed = [];
$nouns = [];
$lists = glob(dirname(__DIR__) . '/packages/web/management/js/fog/*/*.js');
foreach ($lists as $file) {
    $js = (string)file_get_contents($file);
    $name = basename($file);
    if (false === strpos($js, '$.registerListPage(')) {
        continue;
    }
    // Not on a comment line.
    if (preg_match('~^(?!\s*(?://|\*)).*\bnoun:\s*([^,}\n]+)~m', $js, $noun)) {
        $nouns[$name] = $noun[1];
    } elseif (!in_array($name, $plain, true)) {
        $unnamed[] = $name;
    }
}
$t->check(
    'the menu item list names its rows "menu item"',
    "'menu item'" === ($nouns['fog.ipxe.list.js'] ?? '')
);
$t->check(
    'each list has a noun, or is in $plain because its node name reads well or'
    . ' it has no Delete selected: ' . implode(' ', $unnamed),
    [] === $unnamed
);

$t->finish();
