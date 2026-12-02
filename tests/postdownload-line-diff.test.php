<?php
/**
 * The line diff of the History card (#2322 phase 2).
 *
 * fog.postdownload.js holds a small longest-common-subsequence diff and hands
 * it to the page as $.postdownloadLineDiff. This loads the shipped file in
 * node with a stub for jQuery and runs the real function. It pins the three
 * marks (' ' in both, '-' only in the version, '+' only in the editor), the
 * order, the shared start and end, and the cap: after the shared start and
 * end are trimmed, a side with more than 5000 lines left answers null, which
 * the page shows as "too large to compare". A long script with a small
 * change is still compared.
 *
 * Skipped when node is not installed.
 *
 * Usage: php tests/postdownload-line-diff.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    echo "SKIP: no node binary\n";
    exit(0);
}

$js = dirname(__DIR__) . '/packages/web/management/js/fog/postdownload/fog.postdownload.js';
$runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const stub = function() {};
const sandbox = {jQuery: stub, Uint16Array: Uint16Array, String: String, Math: Math};
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), sandbox);
const diff = stub.postdownloadLineDiff;
const show = (d) => d === null ? null : d.map((l) => l.t + l.s);
const big = (n) => Array.from({length: n}, (_, i) => 'l' + i).join('\n');
console.log(JSON.stringify({
  same: show(diff('a\nb\n', 'a\nb\n')),
  change: show(diff('a\nb\nc\n', 'a\nX\nc\n')),
  add: show(diff('a\nc', 'a\nb\nc')),
  del: show(diff('a\nb\nc', 'a\nc')),
  swap: show(diff('x\ny', 'y\nx')),
  empty: show(diff('', 'a\nb')),
  atCap: diff(big(5000), big(5000)) !== null,
  longSmallChange: (function() {
    const a = big(8000).split('\n');
    const b = a.slice();
    b[4000] = 'changed';
    const d = diff(a.join('\n'), b.join('\n'));
    return d === null ? null : d.filter((l) => l.t !== ' ').map((l) => l.t + l.s);
  })(),
  bigMiddle: diff(big(5001) + '\nX', 'Y\n' + big(5001)),
  overFrom: diff(big(5001), 'a'),
  overTo: diff('a', big(5001)),
  tail: show(diff('a\nb', 'a\nb\nc'))
}));
JS;
$file = sys_get_temp_dir() . '/pdh-diff-' . getmypid() . '.js';
file_put_contents($file, $runner);
$out = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($js) . ' 2>&1');
@unlink($file);
$r = json_decode($out, true);

$t = new FogChecks();
$t->check('the page script loads in node and exposes the diff (got: ' . trim($out) . ')', is_array($r));
if (is_array($r)) {
    $t->check('identical texts have no mark but the shared lines', [' a', ' b', ' '] === $r['same']);
    $t->check('a changed line is a - then a +, in order', [' a', '-b', '+X', ' c', ' '] === $r['change']);
    $t->check('an added line is a +', [' a', '+b', ' c'] === $r['add']);
    $t->check('a removed line is a -', [' a', '-b', ' c'] === $r['del']);
    $t->check('a swap keeps one line and moves the other', 3 === count($r['swap']) && 1 === count(array_filter($r['swap'], function ($l) {
        return 0 === strpos($l, ' ');
    })));
    $t->check('an empty version against two lines is two + lines and the empty line is shared or removed', in_array('+a', $r['empty'], true) && in_array('+b', $r['empty'], true));
    $t->check('a line added at the end is a +', [' a', ' b', '+c'] === $r['tail']);
    $t->check('5000 lines on both sides are compared', true === $r['atCap']);
    $t->check(
        'a file of 8000 lines with one changed line is compared, as the cap is on the lines between the shared start and end',
        ['-l4000', '+changed'] === $r['longSmallChange']
    );
    $t->check('more than 5000 differing lines between the shared start and end is null', null === $r['bigMiddle']);
    $t->check('more than 5000 lines on either side answers null (too large to compare)', null === $r['overFrom'] && null === $r['overTo']);
}
$t->finish();
