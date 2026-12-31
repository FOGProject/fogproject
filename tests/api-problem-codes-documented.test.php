<?php
/**
 * Every core problem code has an entry in the user docs.
 *
 * The `type` of an error is a link to api-problems#<code> on
 * docs.fogproject.org. A code with no entry there is a link to nothing. The
 * page is in FOGProject/fog-docs, which this test cannot read, so
 * tests/fixtures/api-problem-codes-documented.txt lists the codes it has.
 * `<class>.not_found` and the plugin codes share one entry each and are not
 * listed (ProblemCode::typeAnchor()).
 *
 * Usage: php tests/api-problem-codes-documented.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\ProblemCode;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('problem-codes-documented');
$t = new FogChecks();

$list = __DIR__ . '/fixtures/api-problem-codes-documented.txt';
$listed = array_values(preg_grep('/^(#|$)/', (array)file($list, FILE_IGNORE_NEW_LINES), PREG_GREP_INVERT));
$core = array_keys(ProblemCode::core());

$missing = array_diff($core, $listed);
$t->check(
    'no docs for: ' . implode(', ', $missing) . '. Add a row with <a id="CODE"></a> to '
    . 'docs/kb/integrations/api-problems.md in FOGProject/fog-docs, then add the code to '
    . 'tests/fixtures/' . basename($list),
    [] === $missing
);
$gone = array_diff($listed, $core);
$t->check(
    'listed, but not in ProblemCode::core(): ' . implode(', ', $gone)
    . '. Remove the row in fog-docs too',
    [] === $gone
);
$sorted = $listed;
sort($sorted);
$t->check('the list is sorted, with no code twice', array_values(array_unique($sorted)) === $listed);

$t->finish();
