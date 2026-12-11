<?php
/**
 * NetworkNames: the name validator, the nameConstraints parse, and the
 * refusal text.
 *
 * #2313, DNS change 2. The DNS Names page and the root daemon both call
 * NetworkNames::validate(), so a hole here is a hole in both. What is pinned:
 *
 *   A  validateName() for every code, run over ONE list of names together with
 *      the installer's _extraServerNameValid() (bash), so the two cannot drift
 *   B  constraints(): a REAL CA made by openssl, parsed; a DNS subtree matches
 *      itself and its subdomains and not a lookalike; an IP-only CA limits no
 *      DNS name; an excluded subtree wins
 *   C  validate(): every refusal, and what passes
 *   D  context(): the chain's CA certificates, not the leaf
 *   E  the refusal text: the name, why, the bases, the installer, and no flag
 *
 * The certificates are made with the openssl command in a unique directory
 * under the system temporary directory (or under FOG_TEST_WORK), removed at the
 * end. With no openssl command the CA checks are skipped.
 *
 * Usage: php tests/network-names.test.php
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

use FOG\Net\NetworkNames as N;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkNames.php';

$t = new FogChecks();

// ---- A. The name rule, in PHP and in bash, over one list -------------------------
$names = [
    'fog.example.com' => '',
    'a' => '',
    'a-b.c-d.example' => '',
    'xn--bcher-kva.example' => '',
    str_repeat('a', 63) . '.example' => '',
    '' => 'missing',
    '*.example.com' => 'wildcard',
    '*' => 'wildcard',
    '192.0.2.10' => 'ip_literal',
    '2001:db8::1' => 'ip_literal',
    'fog.example.com.' => 'bad_name',
    'Fog.example.com' => 'bad_name',
    '-fog.example.com' => 'bad_name',
    'fog-.example.com' => 'bad_name',
    'fog..example.com' => 'bad_name',
    'fog_server.example.com' => 'bad_name',
    'fog example.com' => 'bad_name',
    str_repeat('a', 64) . '.example' => 'bad_name',
    str_repeat('a.', 127) . 'a' => 'too_long',
];
foreach ($names as $name => $code) {
    $name = (string)$name;
    $t->check(
        'A: validateName(' . json_encode(strlen($name) > 40 ? substr($name, 0, 20) . '...' : $name) . ') is ' . json_encode($code),
        $code === N::validateName($name)
    );
}
// The bash twin takes every name but the ones PHP calls a code other than a
// shape code: it has one yes or no, so the check is "valid in both or invalid
// in both". The list goes in on stdin, one per line, so no name touches a
// command line.
$funcs = dirname(__DIR__) . '/lib/common/functions.sh';
$bash = 'set +e; . ' . escapeshellarg($funcs) . ' >/dev/null 2>&1; '
    . 'while IFS= read -r n; do if _extraServerNameValid "$n"; then echo "1"; else echo "0"; fi; done';
$list = array_map('strval', array_keys($names));
// stderr goes to a file, not a pipe: nothing here reads it, and a full pipe
// would block the child.
$errFile = tempnam(sys_get_temp_dir(), 'nn-err-');
$proc = proc_open(['bash', '-c', $bash], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);
if (is_resource($proc)) {
    fwrite($pipes[0], implode("\n", $list) . "\n");
    fclose($pipes[0]);
    $got = array_map('trim', explode("\n", trim((string)stream_get_contents($pipes[1]))));
    fclose($pipes[1]);
    proc_close($proc);
    $same = true;
    $diff = [];
    foreach ($list as $i => $name) {
        $php = '' === N::validateName($name) ? '1' : '0';
        // The empty name is a blank line to `read`, which the loop still sees.
        if (($got[$i] ?? '') !== $php) {
            $same = false;
            $diff[] = $name;
        }
    }
    $t->check(
        'A: the installer (_extraServerNameValid) and the page agree on every name'
        . ($same ? '' : ' (they differ on ' . json_encode($diff) . ')'),
        $same && count($got) === count($list)
    );
} else {
    $t->check('A: bash could be started', false);
}

// The stored LIST, which the page reads through validList() and the installer's
// loader through _extraServerNamesValid(): both refuse the whole list on one bad
// entry. One list per line (a tab or newline inside a list is pinned in
// tests/apply-names.test.sh).
$lists = [
    '' => true,
    'a.example.com' => true,
    'a.example.com b.example.com' => true,
    'A.example.com' => false,
    'a.example.com B.example.com' => false,
    '*.example.com' => false,
    '*' => false,
    'a.example.com *.example.com' => false,
    ' a.example.com' => false,
    'a.example.com ' => false,
    'a.example.com  b.example.com' => false,
    'a.example.com a.example.com' => false,
    'a.example.com 192.0.2.5' => false,
    'a_b.example.com' => false,
];
$bashList = 'set +e; . ' . escapeshellarg($funcs) . ' >/dev/null 2>&1; '
    . 'while IFS= read -r l; do if _extraServerNamesValid "$l"; then echo 1; else echo 0; fi; done';
@unlink($errFile);
$errFile = tempnam(sys_get_temp_dir(), 'nn-err-');
$proc = proc_open(['bash', '-c', $bashList], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);
$listKeys = array_map('strval', array_keys($lists));
if (is_resource($proc)) {
    fwrite($pipes[0], implode("\n", $listKeys) . "\n");
    fclose($pipes[0]);
    $gotL = array_map('trim', explode("\n", trim((string)stream_get_contents($pipes[1]))));
    fclose($pipes[1]);
    proc_close($proc);
}
@unlink($errFile);
foreach ($listKeys as $i => $l) {
    $t->check('A: validList(' . json_encode($l) . ') is ' . json_encode($lists[$l]) . ', in PHP', $lists[$l] === N::validList($l));
    $t->check('A: and the installer agrees on ' . json_encode($l), ($lists[$l] ? '1' : '0') === ($gotL[$i] ?? '?'));
}
$t->check('A: a list with a tab or a newline is refused in PHP', !N::validList("a.example.com\tb.example.com") && !N::validList("a.example.com\nb.example.com"));

// ---- B. A real CA, parsed -----------------------------------------------------------
$work = (getenv('FOG_TEST_WORK') ?: sys_get_temp_dir()) . '/fog-names-' . getmypid();
$haveOpenssl = '' !== trim((string)shell_exec('command -v openssl 2>/dev/null'));
$mint = function ($file, $constraints) use ($work) {
    @mkdir($work, 0700, true);
    $cmd = 'openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1'
        . ' -subj ' . escapeshellarg('/CN=test ca')
        . ' -keyout ' . escapeshellarg($work . '/k.pem')
        . ' -out ' . escapeshellarg($work . '/' . $file)
        . ' -addext basicConstraints=critical,CA:TRUE'
        . ('' === $constraints ? '' : ' -addext ' . escapeshellarg('nameConstraints=critical,' . $constraints))
        . ' >/dev/null 2>&1';
    shell_exec($cmd);
    return (string)@file_get_contents($work . '/' . $file);
};
if (!$haveOpenssl) {
    echo "SKIP  no openssl command; the CA checks are not run\n";
} else {
    $dns = $mint('dns.pem', 'permitted;DNS:example.com,permitted;DNS:lab.test,excluded;DNS:bad.example.com');
    $ip = $mint('ip.pem', 'permitted;IP:10.0.0.0/255.0.0.0');
    $none = $mint('none.pem', '');
    $t->check('B: the certificates were made', '' !== $dns && '' !== $ip && '' !== $none);
    $c = N::constraints($dns);
    $t->check(
        'B: the DNS subtrees are read, lowercase, in order',
        ['example.com', 'lab.test'] === $c['permitted'] && ['bad.example.com'] === $c['excluded']
    );
    $t->check('B: text that is not a certificate gives null', null === N::constraints('not a certificate'));
    $t->check('B: a CA with no nameConstraints gives empty lists', ['permitted' => [], 'excluded' => []] === N::constraints($none));
    $t->check(
        'B: a CA with IP subtrees only lists no DNS subtree',
        ['permitted' => [], 'excluded' => []] === N::constraints($ip)
    );
    $sets = [$c];
    $t->check('B: a DNS subtree contains itself', N::permits($sets, 'example.com'));
    $t->check('B: and its subdomains, at any depth', N::permits($sets, 'a.example.com') && N::permits($sets, 'a.b.example.com'));
    $t->check('B: and the second base', N::permits($sets, 'x.lab.test'));
    $t->check('B: and not a lookalike that ends in the same letters', !N::permits($sets, 'badexample.com'));
    $t->check('B: and not another domain', !N::permits($sets, 'example.org'));
    $t->check('B: and not the parent of a base', !N::permits($sets, 'com'));
    $t->check('B: an excluded subtree wins over a permitted one', !N::permits($sets, 'bad.example.com') && !N::permits($sets, 'x.bad.example.com'));
    $t->check('B: a CA with no DNS subtree limits no name', N::permits([N::constraints($ip)], 'anything.example.org'));
    $t->check('B: a CA with no constraints limits no name', N::permits([N::constraints($none)], 'anything.example.org'));
    $t->check(
        'B: a name must pass EVERY CA of the chain',
        !N::permits([N::constraints($dns), ['permitted' => ['lab.test'], 'excluded' => []]], 'a.example.com')
        && N::permits([N::constraints($dns), ['permitted' => ['lab.test'], 'excluded' => []]], 'a.lab.test')
    );
    $t->check('B: a leading-dot base matches only the names to its left', N::subtreeContains('.example.com', 'a.example.com') && !N::subtreeContains('.example.com', 'example.com'));
    $t->check('B: an empty base matches every name', N::subtreeContains('', 'x.y'));
    $t->check('B: matching is not case sensitive', N::subtreeContains('Example.COM', 'A.example.com'));
    $t->check('B: permittedBases() lists the bases once each', ['example.com', 'lab.test'] === N::permittedBases([$c, $c]));
    $t->check('B: and none for a CA with no DNS subtree', [] === N::permittedBases([N::constraints($ip)]));

    // ---- D. The context -----------------------------------------------------------------
    $serverNames = ['hostname' => 'fog.example.com', 'aliases' => ['a1.example.com'], 'extra' => ['x1.example.com'], 'external' => false];
    $ctx = N::context($serverNames, ['LEAF-NOT-A-CERT', $dns, $none], false);
    $t->check(
        'D: the leaf is skipped and each CA of the chain is read',
        2 === count($ctx['constraints']) && ['example.com', 'lab.test'] === $ctx['constraints'][0]['permitted']
    );
    $t->check(
        'D: the names and the flags are copied',
        'fog.example.com' === $ctx['hostname'] && ['a1.example.com'] === $ctx['aliases']
        && ['x1.example.com'] === $ctx['extra'] && false === $ctx['external'] && false === $ctx['busy']
    );
    $t->check('D: busy is passed on', true === N::context($serverNames, [], true)['busy']);
    $t->check('D: a chain with the leaf alone gives no constraints', null === N::context($serverNames, ['LEAF'], false)['constraints']);
    $t->check('D: no chain gives no constraints', null === N::context($serverNames, null, false)['constraints']);
    $t->check(
        'D: the leaf is never read as a CA, even when it has constraints',
        null === N::context($serverNames, [$dns], false)['constraints']
    );

    // ---- C (with constraints). A name the CA forbids ---------------------------------------
    $ctxCa = N::context($serverNames, ['LEAF', $dns], false);
    $t->check('C: a name inside the CA passes', [] === N::validate('add', 'new.example.com', $ctxCa));
    $t->check('C: a name outside the CA is ca_forbids', ['name' => 'ca_forbids'] === N::validate('add', 'host.example.org', $ctxCa));
    $t->check('C: a name the CA excludes is ca_forbids', ['name' => 'ca_forbids'] === N::validate('add', 'bad.example.com', $ctxCa));
    $t->check('C: with no constraints known the page cannot refuse it (apply-names.sh will)', [] === N::validate('add', 'host.example.org', ['constraints' => null] + $ctx));
    $t->check('C: a removal is never refused by the CA', [] === N::validate('remove', 'x1.example.com', $ctxCa));

    // ---- E. The refusal text ---------------------------------------------------------------------
    $text = N::caForbidsText('host.example.org', N::permittedBases([$c]));
    $t->check('E: it names the name', false !== strpos($text, 'host.example.org'));
    $t->check('E: it says the CA does not permit it and the certificate would not verify', false !== strpos($text, 'does not permit host.example.org') && false !== strpos($text, 'would not verify'));
    $t->check('E: it lists the bases the CA permits', false !== strpos($text, 'example.com, lab.test'));
    $t->check('E: it says another domain needs a new Web CA, which only the installer can create', false !== strpos($text, 'A different domain needs a new Web CA, which only the installer can create.'));
    $t->check('E: it names no installer flag', false === strpos($text, '--') && false === strpos($text, 'reissue'));
    $t->check('E: with no base known it says no base', false === strpos(N::caForbidsText('x.example.org', []), 'permits names under'));
    // The same words, in the page and the wrapper.
    $page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/NetworkManagement.php');
    $wrapper = (string)file_get_contents(dirname(__DIR__) . '/lib/common/apply-names.sh');
    $t->check('E: the page text has the same four parts and no flag', false !== strpos($page, 'does not permit %s, so the certificate') && false !== strpos($page, 'The CA permits names under: %s.') && false !== strpos($page, 'which only') && false === strpos($page, '--reissue-web-ca') && false === strpos($page, '--web-ca-cert'));
    $t->check('E: the wrapper text has the same parts and no flag', false !== strpos($wrapper, 'does not permit ${refused[*]') && false !== strpos($wrapper, 'The CA permits names under:') && false !== strpos($wrapper, 'which only the installer can create') && false === strpos($wrapper, '--reissue-web-ca') && false === strpos($wrapper, '--web-ca-cert'));
}

// ---- C. validate(), with no CA ----------------------------------------------------------------
$ctx = [
    'hostname' => 'fog.example.com',
    'aliases' => ['alias.example.com'],
    'extra' => ['added.example.com'],
    'constraints' => null,
    'external' => false,
    'busy' => false,
];
$v = function ($action, $name, array $over = []) use ($ctx) {
    return N::validate($action, $name, $over + $ctx);
};
$t->check('C: a good add passes', [] === $v('add', 'new.example.com'));
$t->check('C: an unknown action is refused alone', ['action' => 'unknown_action'] === $v('toggle', 'new.example.com'));
$t->check('C: an empty action is refused', ['action' => 'unknown_action'] === $v('', 'new.example.com'));
$t->check('C: an empty name is missing', ['name' => 'missing'] === $v('add', ''));
$t->check('C: a wildcard is refused', ['name' => 'wildcard'] === $v('add', '*.example.com'));
$t->check('C: an IPv4 literal is refused', ['name' => 'ip_literal'] === $v('add', '192.0.2.5'));
$t->check('C: an IPv6 literal is refused', ['name' => 'ip_literal'] === $v('add', 'fd00::1'));
$t->check('C: a name over 253 characters is too long', ['name' => 'too_long'] === $v('add', str_repeat('a', 254)));
$t->check('C: an uppercase name is refused (the page lowercases first)', ['name' => 'bad_name'] === $v('add', 'New.example.com'));
foreach (['fog.example.com' => 'the server name', 'fogserver' => 'fogserver', 'fog-server' => 'fog-server', 'alias.example.com' => 'an installer alias', 'added.example.com' => 'a name added here'] as $n => $why) {
    $t->check('C: ' . $why . ' already exists', ['name' => 'exists'] === $v('add', $n));
}
$t->check('C: a name added here can be removed', [] === $v('remove', 'added.example.com'));
foreach (['fog.example.com' => 'the server name', 'fogserver' => 'fogserver', 'alias.example.com' => 'an installer alias', 'never.example.com' => 'a name that is not there'] as $n => $why) {
    $t->check('C: removing ' . $why . ' is refused', ['name' => 'not_removable'] === $v('remove', $n));
}
$t->check('C: a leaf FOG does not issue refuses an add', isset($v('add', 'new.example.com', ['external' => true])['external']));
$t->check('C: and a removal', isset($v('remove', 'added.example.com', ['external' => true])['external']));
$t->check('C: another open change refuses an add', isset($v('add', 'new.example.com', ['busy' => true])['busy']));
$t->check('C: and a removal', isset($v('remove', 'added.example.com', ['busy' => true])['busy']));
$t->check('C: several refusals are all reported', ['name' => 'wildcard', 'external' => 'external', 'busy' => 'busy'] === $v('add', '*.x', ['external' => true, 'busy' => true]));

if (is_dir($work)) {
    array_map('unlink', glob($work . '/*') ?: []);
    @rmdir($work);
}
$t->finish();
