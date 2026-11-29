<?php
/**
 * A server's IPv6 addresses find its storage node row, as its IPv4 ones do.
 *
 * getLocalGroupTrustedCIDRs() finds this server's storage node row from the
 * addresses getIPAddress() lists, then reads that group's trustedcidrs, which
 * status/freespace.php and status/hw.php honor. Until #2152 it skipped IPv6
 * addresses, so an IPv6-only storage node never got its own group's trusted
 * CIDRs. The list stays one an admin enters per group, so only the lookup
 * that finds the group changes. A node row may hold the IPv6 literal in any
 * form canonicalIP() accepts (bracketed, zero-padded, uppercase).
 *
 * Usage: php tests/trusted-cidrs-ipv6.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('trusted-cidrs-ipv6');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$class = new \ReflectionClass('FOG\Base\FOGBase');
$ipsProp = $class->getProperty('ips');
$ipsProp->setAccessible(true);
$method = $class->getMethod('getLocalGroupTrustedCIDRs');
$method->setAccessible(true);

/**
 * Runs the method with the server holding these addresses, and one storage
 * node row in group 7, whose trusted list is 198.51.100.0/24.
 *
 * @param array  $ips    The addresses getIPAddress() returns.
 * @param string $nodeIP The node row's stored address.
 *
 * @return array the trusted CIDRs the method returns
 */
function trustedFor(array $ips, $nodeIP)
{
    global $db, $ipsProp, $method;
    $ipsProp->setValue(null, $ips);
    $db->responder = function ($sql, $params) use ($nodeIP) {
        // getIds() selects one column: the stored addresses, then the
        // group of the rows whose stored address matched.
        if (false !== strpos($sql, 'ngmGroupID')
            && false !== strpos($sql, 'nfsGroupMembers')
        ) {
            return in_array($nodeIP, $params, true) ? [['ngmGroupID' => 7]] : [];
        }
        if (false !== strpos($sql, 'ngmHostname')) {
            return [['ngmHostname' => $nodeIP]];
        }
        if (false !== strpos($sql, 'ngTrustedCIDRs')) {
            return [['ngTrustedCIDRs' => '198.51.100.0/24']];
        }
        return null;
    };
    $res = $method->invoke(null);
    $db->responder = null;
    return $res;
}

$want = ['198.51.100.0/24'];

$t->check(
    'an IPv6-only server finds its canonical IPv6 node row',
    $want === trustedFor(['fd00::1'], 'fd00::1')
);
$t->check(
    'a bracketed IPv6 node row matches',
    $want === trustedFor(['fd00::1'], '[fd00::1]')
);
$t->check(
    'a zero-padded uppercase IPv6 node row matches',
    $want === trustedFor(['fd00::1'], 'FD00:0:0::1')
);
$t->check(
    'a dual-stack server still finds its IPv4 node row',
    $want === trustedFor(['192.0.2.5', 'fd00::1'], '192.0.2.5')
);
$t->check(
    'a node row for another address gives no CIDRs',
    [] === trustedFor(['fd00::1'], 'fd00::2')
);

/**
 * Asks isTrustedNodeIp() about a caller, with one storage node row holding
 * $nodeIP, and this server's own addresses matching no node row.
 *
 * @param string $remote The caller's REMOTE_ADDR.
 * @param string $nodeIP The node row's stored address.
 *
 * @return bool
 */
function callerTrusted($remote, $nodeIP)
{
    global $db, $ipsProp;
    $ipsProp->setValue(null, ['203.0.113.250']);
    $db->responder = function ($sql, $params) use ($nodeIP) {
        if (false !== strpos($sql, 'ngmGroupID')) {
            return [];
        }
        if (false !== strpos($sql, 'ngmHostname')) {
            return [['ngmHostname' => $nodeIP]];
        }
        return null;
    };
    $res = \FOG\Base\FOGBase::isTrustedNodeIp($remote);
    $db->responder = null;
    return $res;
}

$t->check(
    'a caller at a bracketed IPv6 node address is trusted',
    true === callerTrusted('fd00::1', '[fd00::1]')
);
$t->check(
    'a caller at a zero-padded IPv6 node address is trusted',
    true === callerTrusted('fd00::1', 'FD00:0:0::1')
);
$t->check(
    'a caller at another IPv6 address is not trusted',
    false === callerTrusted('fd00::2', '[fd00::1]')
);
$t->check(
    'an IPv4 caller at the node address is trusted',
    true === callerTrusted('192.0.2.5', '192.0.2.5')
);

/**
 * A node's extra address (nodeAddresses, #2152) identifies it too.
 *
 * Node 3 is in group 7, its primary address is 203.0.113.9, and it has one
 * nodeAddresses row holding $rowAddress. The server holds $ips, and the
 * caller of isTrustedNodeIp() is $remote.
 *
 * @param array  $ips        The addresses getIPAddress() returns.
 * @param string $rowAddress The nodeAddresses row's stored address.
 * @param string $remote     The caller's REMOTE_ADDR, or '' to skip.
 *
 * @return array [trusted CIDRs, caller trusted]
 */
function viaNodeAddress(array $ips, $rowAddress, $remote = '')
{
    global $db, $ipsProp, $method;
    $ipsProp->setValue(null, $ips);
    $db->responder = function ($sql, $params) use ($rowAddress) {
        if (false !== strpos($sql, 'nodeAddresses')) {
            return [['naAddress' => $rowAddress, 'naStorageNodeID' => 3]];
        }
        // The group of the matched node, selected by its id.
        if (false !== strpos($sql, 'ngmGroupID')
            && false !== strpos($sql, 'ngmID')
        ) {
            return in_array(3, $params, false) ? [['ngmGroupID' => 7]] : [];
        }
        if (false !== strpos($sql, 'ngmGroupID')) {
            return [];
        }
        if (false !== strpos($sql, 'ngmHostname')) {
            return [['ngmHostname' => '203.0.113.9']];
        }
        if (false !== strpos($sql, 'ngTrustedCIDRs')) {
            return [['ngTrustedCIDRs' => '198.51.100.0/24']];
        }
        return null;
    };
    $res = [
        $method->invoke(null),
        '' === $remote ? null : \FOG\Base\FOGBase::isTrustedNodeIp($remote),
    ];
    $db->responder = null;
    return $res;
}

$t->check(
    'a server at a node\'s extra IPv6 address finds that node\'s group',
    $want === viaNodeAddress(['fd00::7'], 'fd00::7')[0]
);
$t->check(
    'a bracketed uppercase extra address matches',
    $want === viaNodeAddress(['fd00::7'], '[FD00:0::7]')[0]
);
$t->check(
    'a server at a node\'s extra IPv4 address finds that node\'s group',
    $want === viaNodeAddress(['192.0.2.77'], '192.0.2.77')[0]
);
$t->check(
    'an extra address of another machine gives no CIDRs',
    [] === viaNodeAddress(['fd00::8'], 'fd00::7')[0]
);
$t->check(
    'a caller at a node\'s extra address is trusted',
    true === viaNodeAddress(['198.18.0.1'], '[fd00::7]', 'fd00::7')[1]
);
$t->check(
    'a caller at another address is not trusted by an extra address',
    false === viaNodeAddress(['198.18.0.1'], 'fd00::7', 'fd00::8')[1]
);

$t->finish();
