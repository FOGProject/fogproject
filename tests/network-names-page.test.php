<?php
/**
 * The DNS Names page (#2313, DNS change 2): what it refuses, who may use it,
 * and what it stores.
 *
 * netdnsPost() reads php://input through filter_input() and checks the CSRF
 * token, which a CLI test cannot drive, so the handler's own gates are pinned
 * in its source, the way tests/network-vlans-page.test.php pins netvlansPost():
 * the permission is checked before anything is read, the decision is
 * NetworkNames::validate() on the context the page builds, a request is stored
 * only when no error is left, and every outcome writes an audit row. The text of
 * every refusal code is DRIVEN: the private method that turns a code into a
 * sentence is called for each code.
 *
 *   A  network.dns for the POST, settings.view for the read
 *   B  the handler's gates, in order
 *   C  a sentence for every code, and the CA sentence in four parts
 *   D  the forms the page prints, and the script
 *
 * Usage: php tests/network-names-page.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Net\NetworkNames;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-names-page');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$page = (string)file_get_contents($web . '/src/Pages/NetworkManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- A. The permission ----------------------------------------------------------------
$t->check('A: the read is settings.view', 'settings.view' === Authorization::resolvePagePermission('network', 'netdns', false));
$t->check('A: the write is network.dns', 'network.dns' === Authorization::resolvePagePermission('network', 'netdns', true));

// ---- B. The handler --------------------------------------------------------------------
$post = methodBody($page, 'netdnsPost');
$t->check('B: netdnsPost() exists', '' !== $post);
$p = function ($needle) use ($post) {
    return strpos($post, $needle);
};
$t->check('B: the CSRF check is the first thing it does', 0 === strpos(ltrim($post), 'self::checkAuthAndCSRF();'));
$t->check(
    'B: the permission is checked again before any input is read',
    false !== $p("Authorization::can('network.dns')") && $p("Authorization::can('network.dns')") < $p('filter_input')
);
$t->check('B: a user without it is refused and the handler returns before it stores anything', 1 === preg_match("/can\\('network.dns'\\)\\)\\s*\\{.*?return;\\s*\\}/s", $post) && $p('return;') < $p('->submit('));
$t->check('B: the name is lowercased before it is checked', false !== $p("strtolower(\$read('name'))") && $p("strtolower(\$read('name'))") < $p('NetworkNames::validate('));
$t->check('B: the decision is NetworkNames::validate() on the context the page builds', false !== $p('NetworkNames::validate($action, $name, $context)') && false !== $p('NetworkNames::context('));
$t->check('B: a request is stored only when no error is left', 1 === preg_match('/if \(\[\] === \$errors\) \{\s*\$id = \$manager->submit\(/', $post));
$t->check('B: a second open request (submit returns 0) is a busy refusal, not a silent success', 1 === preg_match("/0 === \\\$id\\) \\{\\s*\\\$errors\\['busy'\\] = 'busy';/", $post));
$t->check('B: a refusal writes DNS_REFUSED with the codes, and the stored request DNS_REQUESTED', false !== $p('Audit::DNS_REFUSED') && false !== $p('Audit::DNS_REQUESTED'));
$t->check('B: the refusal row holds codes and never the typed text (only the lowercase name as the label)', false === strpos(substr($post, (int)$p('Audit::DNS_REFUSED'), 400), "\$read("));
$t->check('B: the audit rows carry the permission', 2 <= substr_count($post, "'permission' => 'network.dns'") + substr_count($post, "'permission' => 'network.dns',"));
$t->check('B: the page never writes a file or runs a tool', 1 !== preg_match('/file_put_contents|exec\(|shell_exec|proc_open|system\(|passthru/', $post));
$t->check('B: the page does not read .fogsettings or a private key', false === strpos($post, '.fogsettings') && false === strpos($post, '.key'));
$t->check('B: the context comes from the shared helper, so the page and the daemon check alike', false !== $p('NetworkNames::context(') && false === strpos($page, '_dnsContext'));

// ---- C. The sentences --------------------------------------------------------------------
$ref = new \ReflectionClass(NetworkManagement::class);
$obj = $ref->newInstanceWithoutConstructor();
$err = $ref->getMethod('_netDnsError');
$err->setAccessible(true);
foreach (['unknown_action', 'missing', 'too_long', 'wildcard', 'ip_literal', 'bad_name', 'exists', 'not_removable', 'external', 'busy', 'ca_forbids'] as $code) {
    $text = (string)$err->invoke($obj, $code, 'host.example.org', ['example.com']);
    $t->check('C: ' . $code . ' has its own sentence', '' !== $text && 'This value is not valid.' !== $text);
}
$t->check('C: a code the page does not know falls back to a plain sentence', 'This value is not valid.' === $err->invoke($obj, 'nope', 'x'));
$ca = (string)$err->invoke($obj, 'ca_forbids', 'host.example.org', ['example.com', 'lab.test']);
$t->check('C: the CA sentence names the name and says the certificate would not verify', false !== strpos($ca, 'host.example.org') && false !== strpos($ca, 'would not verify'));
$t->check('C: it lists the bases the CA permits', false !== strpos($ca, 'example.com, lab.test'));
$t->check('C: it says another domain needs a new Web CA that only the installer can create', false !== strpos($ca, 'A different domain needs a new Web CA, which only the installer can create.'));
$t->check('C: it names no installer flag', false === strpos($ca, '--') && false === strpos($ca, 'reissue'));
$t->check('C: with no base known it leaves the base sentence out', false === strpos((string)$err->invoke($obj, 'ca_forbids', 'host.example.org', []), 'permits names under'));
// The page keeps its own copy (gettext needs a literal msgid); this pins that
// the copy and NetworkNames::caForbidsText() are the same sentence.
$t->check('C: the page sentence is the daemon sentence, word for word', NetworkNames::caForbidsText('host.example.org', ['example.com', 'lab.test']) === $ca);
$t->check('C: and with no base known', NetworkNames::caForbidsText('host.example.org', []) === (string)$err->invoke($obj, 'ca_forbids', 'host.example.org', []));

// ---- D. The forms and the script --------------------------------------------------------------
$cards = methodBody($page, '_dnsEditCards');
$t->check('D: a viewer without network.dns gets no form', 1 === preg_match('/if \(!\$canEdit\) \{\s*return \'\';/', $cards));
$t->check('D: a leaf FOG does not issue gets a notice and no form', 1 === preg_match("/if \\(\\\$names\\['external'\\]\\) \\{.*?return/s", $cards) && strpos($cards, "'external'") < strpos($cards, 'netdns-add-form'));
$t->check('D: the add form posts action=add with a CSRF token', false !== strpos($cards, 'id="netdns-add-form"') && false !== strpos($cards, 'name="action" value="add"') && false !== strpos($cards, 'CSRF::token()'));
$t->check('D: each added name has a remove form with action=remove, escaped', false !== strpos($cards, 'name="action" value="remove"') && false !== strpos($cards, "\$e(\$name)"));
$t->check('D: remove is a danger button on the left, add is the primary on the right', false !== strpos($cards, 'btn btn-danger btn-sm float-start') && false !== strpos($cards, 'btn btn-primary float-end'));
$view = methodBody($page, '_dnsView');
$t->check('D: the page escapes the error, the saved line, and every request row', false !== strpos($view, '$e($error)') && false !== strpos($view, '$e($saved)') && false !== strpos($view, "\$e(\$r['name'])") && false !== strpos($view, "\$e(\$r['message'])"));
$js = $web . '/management/js/fog/network/fog.network.netdns.js';
$t->check('D: the page script submits both forms past disableFormDefaults()', is_file($js) && false !== strpos((string)file_get_contents($js), "\$('#netdns-add-form, .netdns-remove-form').on('submit'") && false !== strpos((string)file_get_contents($js), 'this.submit()'));

$t->finish();
