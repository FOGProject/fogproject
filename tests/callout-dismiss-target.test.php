<?php
/**
 * A dismissible callout names itself as its button's Bootstrap dismiss target (#2596).
 *
 * Bootstrap 5's data-bs-dismiss="alert" trigger closes
 * getElementFromSelector(button) -- the button's data-bs-target -- or else
 * button.closest('.alert'). A callout has no .alert, so without a target the
 * click throws "Cannot read properties of null" and nothing closes.
 *
 * Drives FOGPage::displayAlert(). Cases: callout + dismissible has an id and a
 * matching data-bs-target; two callouts get different ids; the alert form keeps
 * no target; a callout that is not dismissible has no button.
 *
 * Usage: php tests/callout-dismiss-target.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPage;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('callout-dismiss-target');
error_reporting(E_ERROR | E_PARSE);

$fail = 0;
$check = function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail++;
    }
};
$render = function ($dismiss, $callout) {
    ob_start();
    FOGPage::displayAlert('T', 'B', 'info', $dismiss, $callout);
    return ob_get_clean();
};

$a = $render(true, true);
$b = $render(true, true);
$idOf = function ($html) {
    return preg_match('/<div id="([^"]+)" class="callout /', $html, $m) ? $m[1] : null;
};
$targetOf = function ($html) {
    return preg_match('/<button[^>]*data-bs-target="#([^"]+)"/', $html, $m) ? $m[1] : null;
};
$check($idOf($a) !== null, 'callout has an id');
$check($idOf($a) !== null && $targetOf($a) === $idOf($a), 'button data-bs-target names the callout id');
$check($idOf($a) !== $idOf($b), 'two callouts get different ids');

$alert = $render(true, false);
$check(strpos($alert, 'data-bs-target') === false && strpos($alert, ' id=') === false, 'alert form is unchanged');

$plain = $render(false, true);
$check(strpos($plain, '<button') === false, 'non-dismissible callout has no button');

FogTestHarness::verdict($fail ? 1 : 0);
