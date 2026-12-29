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
 *   D  the card, the two dialogs and the JSON answers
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

$t->check(
    'A: the dispatcher gives the list of names settings.view, so the method checks network.dns itself',
    'settings.view' === Authorization::resolvePagePermission('network', 'getnetdnsnames', false)
);
$list = methodBody($page, 'getnetdnsnames');
$t->check(
    'A: the list checks the session first, and refuses with a 403 before it reads a name',
    1 === preg_match(
        "/^\\s*self::checkAuthAndCSRF\\(\\);\\s*if \\(Authorization::refuses\\('network\\.dns'\\)\\) \\{"
        . "\\s*\\\$this->_jsonExit\\(\\s*HTTPResponseCodes::HTTP_FORBIDDEN,/",
        $list
    )
    && strpos($list, 'HTTP_FORBIDDEN') < strpos($list, 'serverNames()')
    && strpos($list, 'HTTP_FORBIDDEN') < strpos($list, '_dnsRequestsView()')
);
$t->check(
    'A: the list holds only the names that this page added',
    1 === substr_count($list, 'serverNames()') && false !== strpos($list, "serverNames()['extra']")
);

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
$t->check('B: a user without it is refused and the handler returns before it stores anything', 1 === preg_match("/can\\('network.dns'\\)\\)\\s*\\{\\s*\\\$this->_jsonExit\\(\\s*HTTPResponseCodes::HTTP_FORBIDDEN,/", $post) && $p('_jsonExit(') < $p('->submit('));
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

// ---- D. The card, the dialogs and the answers -----------------------------------------------
$draw = function ($method, ...$arguments) use ($ref, $obj) {
    $call = $ref->getMethod($method);
    $call->setAccessible(true);
    return (string)$call->invoke($obj, ...$arguments);
};
$names = ['external' => false, 'extra' => ['added.example.com']];
$t->check('D: a viewer without network.dns gets no card', '' === $draw('_dnsEditCards', $names, false));
$notice = $draw('_dnsEditCards', ['external' => true] + $names, true);
$t->check(
    'D: a leaf FOG does not issue gets the notice in the card, with no table, form or button',
    false !== strpos($notice, 'Names Added Here') && false !== strpos($notice, 'managed outside FOG')
    && 1 !== preg_match('/<(table|form|input|button)\b/', $notice)
);
$card = $draw('_dnsEditCards', $names, true);
$t->check(
    'D: the card is the same with and without an added name: the list brings the names',
    $card === $draw('_dnsEditCards', ['extra' => []] + $names, true)
    && 1 === substr_count($card, 'id="netdnsNamesTable"') && false === strpos($card, 'added.example.com')
);
$t->check(
    'D: the card says what FOG removes',
    false !== strpos($card, 'FOG removes only the names that were added on this page.')
);
$add = strpos($card, 'id="netdnsAddModal"');
$remove = strpos($card, 'id="netdnsRemoveModal"');
$t->check(
    'D: the only form and the only fields are in the Add dialog, which posts action=add',
    false !== $add && $add < strpos($card, 'id="netdns-add-form"') && strpos($card, 'id="netdns-name"') < $remove
    && 1 === substr_count($card, '<form') && 2 === substr_count($card, '<input')
    && 1 === substr_count($card, '<input type="hidden" name="action" value="add"/>')
);
$t->check(
    'D: the name field keeps its limits, and Add is the submit button of the form',
    1 === preg_match('/<input type="text"[^>]* id="netdns-name" maxlength="253" autocomplete="off" spellcheck="false"\/>/', $card)
    && 1 === preg_match('/<button id="netdnsAddSend" class="btn btn-primary float-end" type="submit" form="netdns-add-form">Add</', $card)
    && false !== strpos($card, 'maps it to the addresses of this server.')
);
$t->check(
    'D: the Remove dialog says what happens to the certificate',
    false !== strpos(substr($card, (int)$remove), 'FOG issues the web certificate again without this name.')
    && 1 === preg_match('/<button id="netdnsRemoveConfirm" class="btn btn-danger float-end"/', $card)
);
$view = methodBody($page, '_dnsRequestsView');
$t->check(
    'D: every value of a request row is escaped, for the page and for the list',
    false !== strpos($view, "\$e(\$r['name'])") && false !== strpos($view, "\$e(\$r['message'])")
    && false !== strpos($view, "\$e('' !== \$r['by'] ? \$r['by'] : _('Unknown'))")
    && false !== strpos(methodBody($page, '_dnsView'), '<div id="netdns-requests">\' . $this->_dnsRequestsView()')
);
$t->check(
    'D: a refusal is a 422 with all reasons in one text and one for each field',
    1 === preg_match(
        "/HTTP_UNPROCESSABLE_ENTITY,\s*\[\s*'error' => implode\(' ', \\\$list\),\s*'errors' => \\\$list,\s*'title' => \\\$title\s*\]/",
        $post
    ) && false !== $p('$list[$field] = $this->_netDnsError(')
);
$t->check(
    'D: a stored request is a 200 with its message, and no answer is the page',
    1 === preg_match("/HTTP_SUCCESS,\s*\[\s*'msg' => sprintf\(/", $post) && false === $p('echo ')
);

$t->finish();
