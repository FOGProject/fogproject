<?php
/**
 * A storage node with an IPv6 address is found online (#3295).
 *
 * FOGURLRequests::isAvailable() gets the bare address of the node. Without
 * brackets, parse_url() and fsockopen() read the colons as a port, so the node
 * was always offline, and no signed request was sent to it.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <mastacontrola@users.noreply.github.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('online-ipv6');
$t = new FogChecks();

/**
 * Asks isAvailable() about one address.
 *
 * @param string $url  The address or URL.
 * @param int    $port The port.
 *
 * @return bool
 */
function onlineCheck($url, $port)
{
    // The constructor reads settings, and there is no database here.
    $requests = (new \ReflectionClass(\FOG\Net\FOGURLRequests::class))->newInstanceWithoutConstructor();

    return $requests->isAvailable($url, 1, $port)[0];
}

$v4 = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($v4, false), ':'), 1);
$t->check('an IPv4 address is online', onlineCheck('127.0.0.1', $port));
$t->check('a URL is online', onlineCheck("http://127.0.0.1/fog/", $port));
fclose($v4);
$t->check('a closed port is offline', !onlineCheck('127.0.0.1', $port));

$v6 = @stream_socket_server('tcp://[::1]:0');
if (false === $v6) {
    $t->check('CI has IPv6 on the loopback interface', 'true' !== getenv('CI'));
    echo "SKIP the IPv6 checks: this machine has no ::1\n";
} else {
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($v6, false), ':'), 1);
    foreach (['::1', '0:0:0::1', '[::1]', ' ::1 '] as $address) {
        $t->check("the IPv6 address '$address' is online", onlineCheck($address, $port));
    }
    $t->check('a URL with an IPv6 host is online', onlineCheck("http://[::1]/fog/", $port));
    fclose($v6);
}

// The log viewer asks another node for its log by URL.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/status/logtoview.php');
preg_match('#logtoview\.php\',\s*FOGCore::\$httpproto,\s*(?://[^\n]*\s*)*(FOGCore::urlHost\([^\n]*\))\n\);#', $source, $m);
$t->check('the log viewer builds the URL host with urlHost()', isset($m[1]));
$viewerHost = eval(
    'return function ($address, $ip) { return '
    . str_replace('FOGCore::', '\FOG\Base\FOGCore::', $m[1] ?? "''") . '; };'
);
// The typed address, what resolveHostname() gives, and the host of the URL.
// A name can hold a colon and still resolve, so only an IPv6 literal may be
// used as it was typed.
foreach ([
    ['fd00:0::5', 'fd00::5', '[fd00:0::5]'],
    ['[fd00:0::5]', 'fd00::5', '[fd00:0::5]'],
    ['10.0.0.5', '10.0.0.5', '10.0.0.5'],
    ['node1', '10.0.0.5', '10.0.0.5'],
    ['node1:22/fog/a.php?x.localhost', '127.0.0.1', '127.0.0.1'],
    ['[fd00::5]:8080/x.localhost', '127.0.0.1', '127.0.0.1'],
] as list($address, $ip, $want)) {
    $t->check("the log viewer sends '$address' to $want", $want === $viewerHost($address, $ip));
}

// A stored address is an own host in the form that its URL has (#3303).
$own = \FOG\Net\FOGURLRequests::ownHosts(
    ['[fd00::5]', ' [FD00:0::6] ', 'fd00::7', '10.0.0.5', 'Node1', '[node2]', '[]', '[[fd00::8]]', '', null, 'node1']
);
$t->check(
    'only the brackets of an IPv6 address are removed',
    ['fd00::5', 'fd00:0::6', 'fd00::7', '10.0.0.5', 'node1', '[node2]', '[]', '[[fd00::8]]'] === $own
);
foreach (['[fd00::5]', '[FD00:0::6]', '[fd00::7]', '10.0.0.5', 'node1'] as $host) {
    $t->check("$host is an own host", \FOG\Net\FOGURLRequests::isFogHost("https://$host/fog/", $own));
}
foreach (['[fd00::9]', '[fd00::8]', 'node2', '10.0.0.50', 'fd00.example.com'] as $host) {
    $t->check("$host is not an own host", !\FOG\Net\FOGURLRequests::isFogHost("https://$host/fog/", $own));
}
$context = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/FOGURLRequests.php');
$t->check('the request list is built with ownHosts()', false !== strpos($context, "'hosts' => self::ownHosts(\$IPs)"));
$t->finish();
