<?php
/**
 * The shared Select All button takes only the rows that the search shows.
 *
 * On a grid that holds all its rows, Select All also took the rows that the
 * search hides, and a delete after it removed them (#3526). A grid that
 * selects one row only gets no Select All.
 *
 * Usage: php tests/select-all-takes-visible-rows.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
$t = new FogChecks();
$js = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/fog.common.js');
$t->check(
    'Select All has the search selector',
    1 === preg_match("/extend: 'selectAll',(?:\\s*\\/\\/[^\\n]*)*\\s*selectorModifier: \\{search: 'applied'\\}/", $js)
);
$t->check(
    'a grid that selects one row does not get the buttons',
    false !== strpos($js, "if (opts.select === false || (opts.select && opts.select.style === 'single')) {")
);
$t->finish();
