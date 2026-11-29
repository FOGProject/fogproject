<?php
/**
 * FOG\Items\NodeAddress::save(): what a storage node's extra address may be.
 *
 * #2152. The address is stored in canonicalIP() form and its family (4 or
 * 6) is derived from it on every save, whatever the caller set. A hostname
 * is refused: FOS resolves a name itself and can pick either family. An
 * address the node already holds is refused, so a second row cannot
 * overwrite the first through the unique key.
 *
 * Usage: php tests/node-address-model.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Items\NodeAddress;

FogTestHarness::boot('node-address-model');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * Saves a row for node 5, with these existing row ids holding the address.
 *
 * @param string $address  the address to save
 * @param array  $existing ids of rows that already hold it
 * @param int    $id       the id of the row being saved, 0 for a new one
 * @param int    $family   the family the caller sets
 * @param int    $nodeID   the storage node id
 *
 * @return array [NodeAddress, exception message or null, addresses looked up]
 */
function saveAddress($address, array $existing = [], $id = 0, $family = 0, $nodeID = 5)
{
    global $db;
    $looked = [];
    $db->responder = function ($sql, $params) use ($existing, &$looked) {
        if (false !== strpos($sql, 'SELECT `naID` FROM `nodeAddresses`')) {
            $looked[] = array_values((array)$params);
            $rows = [];
            foreach ($existing as $rowID) {
                $rows[] = ['naID' => $rowID];
            }
            return $rows;
        }
        return null;
    };
    $na = (new NodeAddress())
        ->set('storagenodeID', $nodeID)
        ->set('address', $address)
        ->set('family', $family);
    if ($id) {
        $na->set('id', $id);
    }
    $error = null;
    try {
        $na->save();
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    $db->responder = null;
    return [$na, $error, $looked];
}

// Canonical form and family.
list($na, $error) = saveAddress('[FD00:0:0::10]');
$t->check('a bracketed padded IPv6 address saves', null === $error);
$t->check('the IPv6 address is stored canonical', 'fd00::10' === $na->get('address'));
$t->check('its family is 6', 6 === $na->get('family'));

list($na, $error) = saveAddress(' 192.0.2.5 ', [], 0, 6);
$t->check('an IPv4 address saves', null === $error);
$t->check('the IPv4 address is stored trimmed', '192.0.2.5' === $na->get('address'));
$t->check('its family is 4, whatever the caller set', 4 === $na->get('family'));

// Hostnames and other non-literals.
foreach (['node1.example.test', 'node1', 'fe80::1%eth0', '192.0.2.300', ''] as $bad) {
    list(, $error) = saveAddress($bad);
    $t->check(
        "'$bad' is refused",
        null !== $error && false !== strpos($error, 'not a hostname')
    );
}

// Addresses that are never a node's own unicast address. Loopback matters
// most: every server lists 127.0.0.1, so a loopback row would make every
// server sharing the database match this node in the trusted-CIDR lookup.
$refused = [
    '127.0.0.1' => 'loopback',
    '127.0.1.1' => 'loopback',
    '127.255.255.254' => 'loopback',
    '0.0.0.0' => 'unspecified',
    '224.0.0.1' => 'multicast',
    '239.255.255.250' => 'multicast',
    '169.254.10.20' => 'link-local',
    '::1' => 'loopback',
    '[::1]' => 'loopback',
    '::' => 'unspecified',
    'ff02::1' => 'multicast',
    'FF15::9' => 'multicast',
    'fe80::1' => 'link-local',
    'febf::1' => 'link-local',
];
foreach ($refused as $bad => $kind) {
    list(, $error) = saveAddress($bad);
    $t->check(
        "$bad is refused as $kind",
        null !== $error
        && false !== strpos($error, "$kind address cannot be a storage node address")
    );
}
// An IPv4-mapped address stays IPv6 after canonicalIP(), so the IPv4 ranges
// never see it: ::ffff:127.0.0.1 would get past the loopback refusal. The
// whole ::ffff:0:0/96 range is refused, a private one included.
foreach (['::ffff:127.0.0.1', '::ffff:10.0.0.5'] as $bad) {
    list(, $error) = saveAddress($bad);
    $t->check(
        "$bad is refused as IPv4-mapped",
        null !== $error
        && false !== strpos($error, 'Enter an IPv4-mapped address as plain IPv4')
    );
}
// The edges of those ranges stay allowed.
foreach (['126.255.255.255', '128.0.0.1', '0.0.0.1', '223.255.255.255', '240.0.0.1', '169.255.0.1', 'fec0::1', 'fe7f::1', '::2', 'fd00::1'] as $good) {
    list(, $error) = saveAddress($good);
    $t->check("$good is allowed", null === $error);
}

// Duplicates.
list(, $error, $looked) = saveAddress('fd00::10', [9]);
$t->check(
    'an address the node already holds is refused',
    null !== $error && false !== strpos($error, 'already has that address')
);
$t->check(
    'the duplicate check asks for this node and the canonical address',
    [[5, 'fd00::10']] === $looked
);
list(, $error) = saveAddress('FD00::10', [9], 9);
$t->check('re-saving the same row is not a duplicate', null === $error);
list(, $error) = saveAddress('fd00::10', [], 0, 0, 0);
$t->check(
    'a row with no storage node is refused',
    null !== $error && false !== strpos($error, 'storage node is required')
);

// The family helper on its own.
$t->check('familyOf an IPv4 address is 4', 4 === NodeAddress::familyOf('192.0.2.5'));
$t->check('familyOf a bracketed IPv6 address is 6', 6 === NodeAddress::familyOf('[fd00::1]'));
$t->check('familyOf a hostname is 0', 0 === NodeAddress::familyOf('node1.example.test'));

$t->finish();
