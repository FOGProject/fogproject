<?php
/**
 * FOGBase::nodeAddressForFamily(): a storage node's address in one IP family.
 *
 * #2152. Auto (0) returns the primary address unchanged, a hostname
 * included. 4 or 6 returns an IP literal of that family: the primary when it
 * is one; else the primary hostname's record of that family; else the
 * node's first nodeAddresses row of that family; else ''. It never returns
 * the other family, and never a hostname.
 *
 * The resolver is replaced through the resolveForFamily() seam, so no DNS
 * is used. The nodeAddresses rows come from the fake database, filtered by
 * the query's own parameters.
 *
 * Usage: php tests/node-address-family.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('node-address-family');
$db = FogTestHarness::fakeDb();

/**
 * FOGBase with a fixed resolver: name => [family => literal].
 */
class FamilyProbe extends \FOG\Base\FOGBase
{
    /** @var array */
    public static $answers = [];

    /** @var int how many times the resolver was asked */
    public static $asked = 0;

    /**
     * @param string $name   the hostname
     * @param int    $family 4 or 6
     *
     * @return string
     */
    protected static function resolveForFamily($name, $family)
    {
        self::$asked++;
        return (string)(self::$answers[$name][(int)$family] ?? '');
    }
}

/**
 * Asks the helper, with these nodeAddresses rows for node 5.
 *
 * @param string $primary the primary address
 * @param int    $family  0, 4 or 6
 * @param array  $rows    [address, stored family] pairs
 * @param array  $answers the resolver's answers
 * @param int    $nodeID  the node id
 *
 * @return string
 */
function familyAddress($primary, $family, array $rows = [], array $answers = [], $nodeID = 5)
{
    global $db;
    FamilyProbe::$answers = $answers;
    FamilyProbe::$asked = 0;
    $db->responder = function ($sql, $params) use ($rows) {
        if (false === strpos($sql, 'nodeAddresses')) {
            return null;
        }
        // The query filters on the node and the family, in that order.
        $values = array_values((array)$params);
        $out = [];
        foreach ($rows as $row) {
            if (5 == ($values[0] ?? null) && $row[1] == ($values[1] ?? null)) {
                $out[] = ['naAddress' => $row[0]];
            }
        }
        return $out;
    };
    $res = FamilyProbe::nodeAddressForFamily($nodeID, $primary, $family);
    $db->responder = null;
    return $res;
}

$t = new FogChecks();

// Auto: today's behavior, the primary unchanged.
$t->check('Auto keeps a hostname primary', 'node.example.test' === familyAddress('node.example.test', 0, [['fd00::2', 6]]));
$t->check('Auto keeps an IPv4 primary', '192.0.2.5' === familyAddress('192.0.2.5', 0, [['fd00::2', 6]]));
$t->check('Auto keeps an IPv6 primary as stored', '[fd00::1]' === familyAddress('[fd00::1]', 0));
$t->check('Auto does not resolve', 0 === FamilyProbe::$asked);

// A literal primary of the family.
$t->check('IPv4: an IPv4 primary', '192.0.2.5' === familyAddress('192.0.2.5', 4, [['192.0.2.99', 4]]));
$t->check('IPv6: an IPv6 primary, canonical', 'fd00::1' === familyAddress('[FD00:0::1]', 6, [['fd00::2', 6]]));

// A literal primary of the other family: the extra rows.
$t->check('IPv6 on an IPv4 node: the IPv6 row', 'fd00::2' === familyAddress('192.0.2.5', 6, [['fd00::2', 6]]));
$t->check('IPv4 on an IPv6 node: the IPv4 row', '192.0.2.7' === familyAddress('fd00::1', 4, [['192.0.2.7', 4], ['192.0.2.8', 4]]));
$t->check('IPv6 on an IPv4 node with no IPv6 row: none', '' === familyAddress('192.0.2.5', 6, [['192.0.2.7', 4]]));
$t->check('IPv4 on an IPv6 node with no row: none', '' === familyAddress('fd00::1', 4));

// A hostname primary: its record of that family only.
$answers = ['node.example.test' => [4 => '192.0.2.40', 6 => 'fd00::40']];
$t->check('IPv4: a hostname resolves to its A record', '192.0.2.40' === familyAddress('node.example.test', 4, [], $answers));
$t->check('IPv6: a hostname resolves to its AAAA record', 'fd00::40' === familyAddress('node.example.test', 6, [], $answers));
$t->check(
    'IPv6: a hostname with no AAAA record falls back to the row',
    'fd00::2' === familyAddress('node.example.test', 6, [['fd00::2', 6]], ['node.example.test' => [4 => '192.0.2.40']])
);
$t->check(
    'IPv6: a hostname with an A record only and no row: none',
    '' === familyAddress('node.example.test', 6, [], ['node.example.test' => [4 => '192.0.2.40']])
);

// Never the other family, never a hostname.
$t->check(
    'IPv6: a resolver answer of the other family is skipped',
    '' === familyAddress('node.example.test', 6, [], ['node.example.test' => [6 => '192.0.2.40']])
);
$t->check(
    'IPv6: a row stored as family 6 that holds an IPv4 address is skipped',
    '' === familyAddress('192.0.2.5', 6, [['192.0.2.9', 6]])
);
$t->check(
    'IPv4: a row stored as family 4 that holds a name is skipped',
    '' === familyAddress('fd00::1', 4, [['node.example.test', 4]])
);
$t->check('an unknown family is Auto', 'node.example.test' === familyAddress('node.example.test', 5));
$t->check('no node id: no row lookup', '' === familyAddress('192.0.2.5', 6, [['fd00::2', 6]], [], 0));

// sessionNodeAddress(): the same answer, and the one refusal when empty.
$db->responder = function ($sql) {
    return false !== strpos($sql, 'nodeAddresses') ? [] : null;
};
$t->check('session address, Auto: the primary', 'node.example.test' === FamilyProbe::sessionNodeAddress(5, 'node.example.test', null));
$t->check('session address, IPv4: the literal', '192.0.2.5' === FamilyProbe::sessionNodeAddress(5, '192.0.2.5', '4'));
$refusal = null;
try {
    FamilyProbe::sessionNodeAddress(5, '192.0.2.5', 6);
} catch (\Exception $e) {
    $refusal = $e->getMessage();
}
$db->responder = null;
$t->check(
    'session address, IPv6 with none: refused with the one message',
    'The storage node has no IPv6 address for this multicast session' === $refusal
);

$t->finish();
