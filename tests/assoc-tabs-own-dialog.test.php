<?php
/**
 * Each association tab of a page has its own Remove dialog.
 *
 * $.registerAssociationTab() finds the dialog by `item`. Two tabs of one page
 * with the same item share an ID, and the browser takes the dialog in the
 * first tab. That tab is hidden, so "Remove selected" on the second one showed
 * no dialog and nothing could be removed. The Site page did that for
 * "Site Granted To User Groups".
 *
 * Source-level, over every edit script. It also checks that the Site page
 * draws the dialogs that its script asks for.
 *
 * Usage: php tests/assoc-tabs-own-dialog.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web/';
$fails = 0;
$tabs = 0;
$check = function ($label, $ok) use (&$fails) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $fails += $ok ? 0 : 1;
};
/**
 * The slug and the item of each association tab in a script.
 *
 * @param string $file the script
 *
 * @return array slug => item
 */
$itemsOf = function ($file) {
    preg_match_all(
        "/registerAssociationTab\(\{(.*?)\n\s*\}\)/s",
        (string)file_get_contents($file),
        $calls
    );
    $items = [];
    foreach ($calls[1] as $call) {
        if (preg_match("/\bslug: '([^']+)'/", $call, $slug)
            && preg_match("/\bitem: '([^']+)'/", $call, $item)
        ) {
            $items[$slug[1]] = $item[1];
        }
    }
    return $items;
};

foreach (glob($web . 'management/js/fog/*/*.js') ?: [] as $file) {
    $items = $itemsOf($file);
    $tabs += count($items);
    if (count($items) > 1) {
        $check(
            basename($file) . ': ' . count($items) . ' tabs, each with its own dialog',
            count(array_unique($items)) === count($items)
        );
    }
}
$check('the scripts were read (' . $tabs . ' tabs)', $tabs > 10);

preg_match_all(
    "/renderAssocTab\(\s*'([^']+)',\s*_\([^)]*\),\s*_\([^)]*\),\s*(?:\/\/[^\n]*\s*)*'([^']+)'/",
    (string)file_get_contents($web . 'src/Pages/SiteManagement.php'),
    $drawn
);
$drawn = array_combine($drawn[1], $drawn[2]);
$asked = $itemsOf($web . 'management/js/fog/site/fog.site.edit.js');
ksort($drawn);
ksort($asked);
$check('the Site page draws the dialogs that its script asks for', $asked && $drawn === $asked);

echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit($fails ? 1 : 0);
