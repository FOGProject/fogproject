<?php
/**
 * create_update_node.php's holdsAddress() says whether this machine holds an
 * address, by reading the local interface list.
 *
 * GH-2529. The nodeIp command moves a node record only to an address the box
 * holds. A first version bound a socket to the address, which succeeds for ANY
 * IPv4 address when net.ipv4.ip_nonlocal_bind is 1 (keepalived and HAProxy
 * hosts). This runs the REAL function body, lifted from the shipped file,
 * against this machine's real interfaces:
 *
 *   - an address taken from net_get_interfaces() is held, in every spelling
 *     (IPv6 zero-padded, IPv4-mapped);
 *   - a TEST-NET address (192.0.2.1, 198.51.100.7, 2001:db8::7) is not;
 *   - anything that is not an address is not held, and is never resolved;
 *   - moveNodeAddress() still refuses loopback, which the machine does hold;
 *   - moveNodeAddress() refuses every IPv4-mapped address, including
 *     ::ffff:127.0.0.1. Only a PHP 7.4 run can catch a regression of that:
 *     PHP 8's reserved-range flag refuses mapped addresses by itself.
 *
 * Usage: php tests/node-holds-address.test.php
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

$src = dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php';
$code = (string) file_get_contents($src);

/**
 * One function's text, from its "function name(" to its closing brace.
 *
 * @param string $code The file.
 * @param string $name The function.
 *
 * @return string
 */
function liftFunction($code, $name)
{
    $start = strpos($code, "function $name(");
    if (false === $start) {
        fwrite(STDERR, "$name() not found\n");
        exit(1);
    }
    $depth = 0;
    for ($i = strpos($code, '{', $start), $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i] && 0 === --$depth) {
            return substr($code, $start, $i - $start + 1);
        }
    }
    fwrite(STDERR, "unbalanced braces in $name()\n");
    exit(1);
}

// The address rules are the shipped shared class.
require_once dirname(__DIR__) . '/packages/web/src/Net/NodeRecordRules.php';
class_alias('FOG\Net\NodeRecordRules', 'NodeRecordRules');

$holds = eval('return ' . str_replace('function holdsAddress(', 'function (', liftFunction($code, 'holdsAddress')) . ';');
$move = eval('return ' . str_replace('function moveNodeAddress(', 'function (', liftFunction($code, 'moveNodeAddress')) . ';');

$results = [];
/**
 * Prints one result and returns it.
 *
 * @param string $label What the assertion proves.
 * @param bool   $cond  Whether it held.
 *
 * @return bool
 */
function check($label, $cond)
{
    echo ($cond ? '  ok    ' : '  FAIL  '), $label, "\n";
    return $cond;
}

$local = [];
foreach (net_get_interfaces() ?: [] as $interface) {
    foreach ((array) ($interface['unicast'] ?? []) as $entry) {
        if (isset($entry['address'])) {
            $local[] = explode('%', $entry['address'])[0];
        }
    }
}
$results[] = check('this machine has at least one interface address to test with', [] !== $local);
foreach (array_slice($local, 0, 6) as $address) {
    $results[] = check("an address on a local interface is held ($address)", true === $holds($address));
}
foreach ($local as $address) {
    if (false !== strpos($address, ':')) {
        // Zero-padded spelling of the same IPv6 address.
        $expanded = implode(':', str_split(bin2hex((string) inet_pton($address)), 4));
        $results[] = check("the expanded spelling of $address is held too", true === $holds($expanded));
        break;
    }
}
foreach ($local as $address) {
    if (false === strpos($address, ':')) {
        $results[] = check("the IPv4-mapped spelling of $address is held too", true === $holds("::ffff:$address"));
        break;
    }
}
foreach (['192.0.2.1', '198.51.100.7', '203.0.113.9', '2001:db8::7'] as $address) {
    if (in_array($address, $local, true)) {
        continue;
    }
    $results[] = check("a TEST-NET address is not held ($address)", false === $holds($address));
}
foreach (['', 'localhost', 'example.com', '10.0.0', '1.2.3.4;reboot', 'not-an-ip'] as $junk) {
    $results[] = check("not an address, not held, not resolved ('$junk')", false === $holds($junk));
}

// The machine holds loopback, so holdsAddress() says true for it, and the
// reserved-range refusal in moveNodeAddress() is what stops the move.
$results[] = check('loopback 127.0.0.1 is held (it is on lo)', true === $holds('127.0.0.1'));
[$status] = $move('10.0.0.5', '127.0.0.1', '', $holds('127.0.0.1'));
$results[] = check('a move to loopback is still refused (400)', 400 === $status);
// PHP 7.4's reserved-range flag lets ::ffff:127.0.0.1 through, and
// holdsAddress() maps it to 127.0.0.1, so the mapped-form refusal is what stops
// it. Same for any mapped address: it would also slip past the string
// duplicate check.
[$status] = $move('10.0.0.5', '::ffff:127.0.0.1', '', $holds('::ffff:127.0.0.1'));
$results[] = check('a move to mapped loopback ::ffff:127.0.0.1 is refused (400)', 400 === $status);
[$status] = $move('10.0.0.5', '::ffff:192.0.2.7', '', true);
$results[] = check('a move to any IPv4-mapped address is refused (400), even when held', 400 === $status);

$failed = count(array_filter($results, function ($r) {
    return !$r;
}));
printf("\n%d passed, %d failed\n", count($results) - $failed, $failed);
exit($failed > 0 ? 1 : 0);
