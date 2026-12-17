<?php
/**
 * The iPXE menu edit form stores the parameters with LF line ends (#3054).
 *
 * A browser posts a textarea with CRLF. IpxeManagement::_postedParams() used
 * to keep the CR, so a General-tab save that changed nothing in the
 * parameters still rewrote them, and the stock login-chain rows no longer
 * matched their stock text. It now turns CRLF and a lone CR into LF before
 * the trim.
 *
 * Usage: php tests/ipxe-posted-params.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('ipxe-posted-params');
FogTestHarness::fakeDb();

$t = new FogChecks();

$posted = function ($value) {
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => ['params' => $value]];
    return FogTestHarness::callStatic('IpxeManagement', '_postedParams', []);
};

$t->check(
    'CRLF line ends are stored as LF',
    "login\nparams\nparam arch \${arch}" === $posted("login\r\nparams\r\nparam arch \${arch}\r\n")
);
$t->check(
    'a lone CR is stored as LF',
    "a\nb" === $posted("a\rb")
);
$t->check(
    'LF text is unchanged, and the ends are still trimmed',
    "a\nb" === $posted("  a\nb \n")
);
$t->check('no params is the empty string', '' === $posted(null));

$t->finish();
