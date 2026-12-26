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

$t->finish();
